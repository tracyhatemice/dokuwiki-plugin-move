<?php

/**
 * Move Plugin Operation Execution
 *
 * @license    GPL 2 (http://www.gnu.org/licenses/gpl.html)
 * @author     Michael Hamann <michael@content-space.de>
 * @author     Gary Owen <gary@isection.co.uk>
 * @author     Andreas Gohr <gohr@cosmocode.de>
 */

use dokuwiki\Extension\Event;
use dokuwiki\Extension\Plugin;
use dokuwiki\Search\Collection\PageMetaCollection;
use dokuwiki\Search\Exception\SearchException;
use dokuwiki\Search\Index\MemoryIndex;
use dokuwiki\Search\Index\TupleOps;
use dokuwiki\Search\Indexer;
use dokuwiki\Search\MetadataSearch;

class helper_plugin_move_op extends Plugin
{
    /**
     * @var string symbol to make move operations easily recognizable in change log
     */
    public $symbol = '↷';

    /**
     * @var array stores the affected pages of the last operation
     */
    protected $affectedPages = array();

    /**
     * Check if the given page can be moved to the given destination
     *
     * @param $src
     * @param $dst
     * @return bool
     */
    public function checkPage($src, $dst)
    {
        // Check we have rights to move this document
        if (!page_exists($src)) {
            msg(sprintf($this->getLang('notexist'), $src), -1);
            return false;
        }
        if (auth_quickaclcheck($src) < AUTH_EDIT) {
            msg(sprintf($this->getLang('norights'), $src), -1);
            return false;
        }

        // Check file is not locked
        // checklock checks if the page lock hasn't expired and the page hasn't been locked by another user
        // the file exists check checks if the page is reported unlocked if a lock exists which means that
        // the page is locked by the current user
        if (checklock($src) !== false || @file_exists(wikiLockFN($src))) {
            msg(sprintf($this->getLang('filelocked'), $src), -1);
            return false;
        }

        // Has the document name and/or namespace changed?
        if ($src == $dst) {
            msg(sprintf($this->getLang('notchanged'), $src), -1);
            return false;
        }

        // Check the page does not already exist
        if (page_exists($dst)) {
            msg(sprintf($this->getLang('exists'), $src, $dst), -1);
            return false;
        }

        // Check if the current user can create the new page
        if (auth_quickaclcheck($dst) < AUTH_CREATE) {
            msg(sprintf($this->getLang('notargetperms'), $dst), -1);
            return false;
        }

        return true;
    }

    /**
     * Check if the given media file can be moved to the given destination
     *
     * @param $src
     * @param $dst
     * @return bool
     */
    public function checkMedia($src, $dst)
    {
        // Check we have rights to move this document
        if (!file_exists(mediaFN($src))) {
            msg(sprintf($this->getLang('medianotexist'), $src), -1);
            return false;
        }
        if (auth_quickaclcheck($src) < AUTH_DELETE) {
            msg(sprintf($this->getLang('nomediarights'), $src), -1);
            return false;
        }

        // Has the document name and/or namespace changed?
        if ($src == $dst) {
            msg(sprintf($this->getLang('medianotchanged'), $src), -1);
            return false;
        }

        // Check the page does not already exist
        if (@file_exists(mediaFN($dst))) {
            msg(sprintf($this->getLang('mediaexists'), $src, $dst), -1);
            return false;
        }

        // Check if the current user can create the new page
        if (auth_quickaclcheck($dst) < AUTH_UPLOAD) {
            msg(sprintf($this->getLang('nomediatargetperms'), $dst), -1);
            return false;
        }

        // check if the file extension is unchanged
        if (pathinfo(mediaFN($src), PATHINFO_EXTENSION) !== pathinfo(mediaFN($dst), PATHINFO_EXTENSION)) {
            msg($this->getLang('extensionchange'), -1);
            return false;
        }

        return true;
    }

    /**
     * Execute a page move/rename
     *
     * @param string $src original ID
     * @param string $dst new ID
     * @return bool
     */
    public function movePage($src, $dst)
    {
        if (!$this->checkPage($src, $dst)) return false;

        // lock rewrites (always released in finally)
        helper_plugin_move_rewrite::addLock();
        try {
            /** @var helper_plugin_move_rewrite $Rewriter */
            $Rewriter = plugin_load('helper', 'move_rewrite');

            // remember what this page was called before the move in meta data
            $Rewriter->setSelfMoveMeta($src);

            // MetadataSearch::backlinks() is not used here, as it does hidden page and ACL checks
            // but we really need all pages referencing $src
            $affected_pages = (new MetadataSearch())->lookupKey('relation_references', $src);
            // the current page is always affected, because all relative links may have changed
            $affected_pages[] = $dst;
            $affected_pages = array_unique($affected_pages);

            $src_ns   = getNS($src);
            $src_name = noNS($src);
            $dst_ns   = getNS($dst);
            $dst_name = noNS($dst);

            // pass this info on to other plugins
            $eventdata = array(
                // this is for compatibility to old plugin
                'opts'           => array(
                    'ns'      => $src_ns,
                    'name'    => $src_name,
                    'newns'   => $dst_ns,
                    'newname' => $dst_name,
                ),
                'affected_pages' => &$affected_pages,
                'src_id'         => $src,
                'dst_id'         => $dst,
            );

            // give plugins the option to add their own meta files to the list of files that need to be moved
            // to the oldfiles/newfiles array or to adjust their own metadata, database, ...
            // and to add other pages to the affected pages
            $event = new Event('PLUGIN_MOVE_PAGE_RENAME', $eventdata);
            if ($event->advise_before()) {
                lock($src);
                try {
                    /** @var helper_plugin_move_file $FileMover */
                    $FileMover = plugin_load('helper', 'move_file');

                    // Move the Subscriptions & Indexes
                    if (
                        ($idx_msg = $this->renameIndexedPage($src, $dst)) !== true
                        || ($idx_msg = $this->renameMetaValue('relation_references', $src, $dst)) !== true
                    ) {
                        msg(sprintf($this->getLang('indexerror'), $idx_msg), -1);
                        return false;
                    }
                    if (!$FileMover->movePageMeta($src_ns, $src_name, $dst_ns, $dst_name)) {
                        msg(sprintf($this->getLang('metamoveerror'), $src), -1);
                        return false;
                    }

                    // prepare the summary for the changelog entry
                    if ($src_ns == $dst_ns) {
                        $lang_key = 'renamed';
                    } elseif ($src_name == $dst_name) {
                        $lang_key = 'moved';
                    } else {
                        $lang_key = 'move_rename';
                    }
                    $summary = $this->symbol . ' ' . sprintf($this->getLang($lang_key), $src, $dst);

                    // Wait a second when the page has just been rewritten
                    $oldRev = filemtime(wikiFN($src));
                    if ($oldRev == time()) sleep(1);

                    // Save the updated document in its new location
                    $text = rawWiki($src);
                    saveWikiText($dst, $text, $summary);

                    // Delete the original file
                    if (@file_exists(wikiFN($dst))) {
                        saveWikiText($src, '', $summary);
                    }

                    // Move the old revisions
                    if (!$FileMover->movePageAttic($src_ns, $src_name, $dst_ns, $dst_name)) {
                        // it's too late to stop the move, so just display a message.
                        msg(sprintf($this->getLang('atticmoveerror'), $src), -1);
                    }

                    // Add meta data to all affected pages, so links get updated later
                    foreach ($affected_pages as $id) {
                        $Rewriter->setMoveMeta($id, $src, $dst, 'pages');
                    }
                } finally {
                    unlock($src);
                }
            }
            $event->advise_after();

            // store this for later use
            $this->affectedPages = $affected_pages;

            return true;
        } finally {
            // always unlock rewrites
            helper_plugin_move_rewrite::removeLock();
        }
    }

    /**
     * Execute a media file move/rename
     *
     * @param string $src original ID
     * @param string $dst new ID
     * @return bool true if the move was successfully executed
     */
    public function moveMedia($src, $dst)
    {
        if (!$this->checkMedia($src, $dst)) return false;

        // get all pages using this media
        $affected_pages = (new MetadataSearch())->lookupKey('relation_media', $src);

        $src_ns   = getNS($src);
        $src_name = noNS($src);
        $dst_ns   = getNS($dst);
        $dst_name = noNS($dst);

        // pass this info on to other plugins
        $eventdata = array(
            // this is for compatibility to old plugin
            'opts'           => array(
                'ns'      => $src_ns,
                'name'    => $src_name,
                'newns'   => $dst_ns,
                'newname' => $dst_name,
            ),
            'affected_pages' => &$affected_pages,
            'src_id'         => $src,
            'dst_id'         => $dst,
        );

        // give plugins the option to add their own meta files to the list of files that need to be moved
        // to the oldfiles/newfiles array or to adjust their own metadata, database, ...
        // and to add other pages to the affected pages
        $event = new Event('PLUGIN_MOVE_MEDIA_RENAME', $eventdata);
        if ($event->advise_before()) {
            /** @var helper_plugin_move_file $FileMover */
            $FileMover = plugin_load('helper', 'move_file');
            /** @var helper_plugin_move_rewrite $Rewriter */
            $Rewriter = plugin_load('helper', 'move_rewrite');

            // Move the Subscriptions & Indexes
            if (($idx_msg = $this->renameMetaValue('relation_media', $src, $dst)) !== true) {
                msg(sprintf($this->getLang('indexerror'), $idx_msg), -1);
                return false;
            }
            if (!$FileMover->moveMediaMeta($src_ns, $src_name, $dst_ns, $dst_name)) {
                msg(sprintf($this->getLang('mediametamoveerror'), $src), -1);
                return false;
            }

            // prepare directory
            io_createNamespace($dst, 'media');

            // move it FIXME this does not create a changelog entry!
            if (!io_rename(mediaFN($src), mediaFN($dst))) {
                msg(sprintf($this->getLang('mediamoveerror'), $src), -1);
                return false;
            }

            // clean up old ns
            io_sweepNS($src, 'mediadir');

            // Move the old revisions
            if (!$FileMover->moveMediaAttic($src_ns, $src_name, $dst_ns, $dst_name)) {
                // it's too late to stop the move, so just display a message.
                msg(sprintf($this->getLang('mediaatticmoveerror'), $src), -1);
            }

            // Add meta data to all affected pages, so links get updated later
            foreach ($affected_pages as $id) {
                $Rewriter->setMoveMeta($id, $src, $dst, 'media');
            }
        }
        $event->advise_after();

        // store this for later use
        $this->affectedPages = $affected_pages;

        return true;
    }

    /**
     * Rename a page in DokuWiki's modern search index.
     *
     * @param string $oldpage
     * @param string $newpage
     * @return bool|string true on success, error string on failure
     */
    protected function renameIndexedPage(string $oldpage, string $newpage): bool|string
    {
        try {
            $result = (new Indexer())->renamePage($oldpage, $newpage);
            if ($result === false && $oldpage !== $newpage) {
                return 'page is not in index';
            }
            return $result;
        } catch (SearchException $e) {
            return $e->getMessage();
        }
    }

    /**
     * Rename or merge a metadata value in a PageMetaCollection index.
     *
     * @param string $key metadata collection key (e.g. 'relation_references', 'relation_media')
     * @param string $oldvalue old token value
     * @param string $newvalue new token value
     * @return bool|string true on success, error string on failure
     */
    protected function renameMetaValue(string $key, string $oldvalue, string $newvalue): bool|string
    {
        if ($oldvalue === $newvalue) {
            return true;
        }
        try {
            $collection = new PageMetaCollection($key);
            $collection->lock();
            try {
                $tokenIndex = $collection->getTokenIndex();
                $matches = $tokenIndex->search('/^' . preg_quote($oldvalue, '/') . '$/');
                if ($matches === []) {
                    return true;
                }
                $oldid = array_key_first($matches);

                $newMatches = $tokenIndex->search('/^' . preg_quote($newvalue, '/') . '$/');
                if ($newMatches !== []) {
                    $newid = array_key_first($newMatches);
                    $freqIndex = $collection->getFrequencyIndex();
                    $reverseIndex = $collection->getReverseIndex();
                    $oldFreqLine = $freqIndex->retrieveRow($oldid);

                    if ($oldFreqLine !== '') {
                        $newFreqLine = $freqIndex->retrieveRow($newid);
                        foreach (TupleOps::parseTuples($oldFreqLine) as $entityId => $count) {
                            $newFreqLine = TupleOps::updateTuple($newFreqLine, $entityId, $count);

                            $reverseRow = $reverseIndex->retrieveRow((int)$entityId);
                            $keyline = explode(':', $reverseRow);
                            $keyline = array_diff($keyline, [(string)$oldid]);
                            if (!in_array((string)$newid, $keyline, true)) {
                                $keyline[] = (string)$newid;
                            }
                            $reverseIndex->changeRow(
                                (int)$entityId,
                                implode(':', array_filter($keyline, static fn($v) => $v !== ''))
                            );
                        }
                        $freqIndex->changeRow($oldid, '');
                        $freqIndex->changeRow($newid, $newFreqLine);
                        if ($freqIndex instanceof MemoryIndex) {
                            $freqIndex->save();
                        }
                    }
                } else {
                    $tokenIndex->changeRow($oldid, $newvalue);
                    if ($tokenIndex instanceof MemoryIndex) {
                        $tokenIndex->save();
                    }
                }
            } finally {
                $collection->unlock();
            }
            return true;
        } catch (SearchException $e) {
            return $e->getMessage();
        }
    }

    /**
     * Get a list of pages that where affected by the last successful move operation
     *
     * @return array
     */
    public function getAffectedPages()
    {
        return $this->affectedPages;
    }
}
