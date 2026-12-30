<?php

use dokuwiki\Cache\CacheParser;
use dokuwiki\Extension\ActionPlugin;
use dokuwiki\Extension\Event;
use dokuwiki\Extension\EventHandler;

/**
 * Move Plugin Page Rewrite Functionality
 *
 * @license    GPL 2 (http://www.gnu.org/licenses/gpl.html)
 * @author     Andreas Gohr <gohr@cosmocode.de>
 */
class action_plugin_move_rewrite extends ActionPlugin
{
    /**
     * Register event handlers.
     *
     * @param EventHandler $controller The plugin controller
     */
    public function register(EventHandler $controller)
    {
        $controller->register_hook('IO_WIKIPAGE_READ', 'AFTER', $this, 'handle_read', []);
        $controller->register_hook('PARSER_CACHE_USE', 'BEFORE', $this, 'handle_cache', []);
    }

    /**
     * Rewrite pages when they are read and they need to be updated.
     *
     * @param Event $event The event object
     * @param mixed $param Optional parameters (not used)
     */
    public function handle_read(Event $event, $param)
    {
        global $ACT, $conf;
        static $stack = [];
        // handle only reads of the current revision
        if (!empty($event->data[3])) {
            return;
        }

        // only rewrite if not in move already
        $save = !helper_plugin_move_rewrite::isLocked();

        $id = $event->data[2];
        if (!empty($event->data[1])) {
            $id = $event->data[1] . ':' . $id;
        }

        if (!$id) {
            // try to reconstruct the id from the filename
            $path = (string)($event->data[0][0] ?? '');
            $datadir = rtrim((string)($conf['datadir'] ?? ''), '/');
            if ($datadir !== '' && str_starts_with($path, $datadir . '/')) {
                $path = substr($path, strlen($datadir) + 1);
                $id = pathID($path);
            }
        }

        if (!$id || isset($stack[$id])) {
            return;
        }

        // Don't change the page when the user is currently changing the page content or the page is locked
        $forbidden_actions = ['save', 'preview', 'recover', 'revert'];
        if (
            (isset($ACT) && (
                in_array($ACT, $forbidden_actions, true) ||
                (is_array($ACT) && in_array(key($ACT), $forbidden_actions, true))
            )) ||
            // checklock checks if the page lock hasn't expired and the page hasn't been locked by another user
            // the file exists check checks if the page is reported unlocked if a lock exists which means that
            // the page is locked by the current user
            checklock($id) !== false ||
            @file_exists(wikiLockFN($id))
        ) {
            return;
        }

        /** @var helper_plugin_move_rewrite|null $helper */
        $helper = plugin_load('helper', 'move_rewrite', true);
        if ($helper !== null) {
            $stack[$id] = true;
            try {
                $event->result = $helper->rewritePage($id, $event->result, $save);
            } finally {
                unset($stack[$id]);
            }
        }
    }

    /**
     * Handle the cache events, it looks if a page needs to be rewritten so it can expire the cache of the page
     *
     * @param Event $event The event object
     * @param mixed $param Optional parameters (not used)
     */
    public function handle_cache(Event $event, $param)
    {
        global $conf;
        /** @var CacheParser $cache */
        $cache = $event->data;
        $id = $cache->page;
        if (!$id) {
            // try to reconstruct the id from the filename
            $path = (string)$cache->file;
            $datadir = rtrim((string)($conf['datadir'] ?? ''), '/');
            if ($datadir !== '' && str_starts_with($path, $datadir . '/')) {
                $path = substr($path, strlen($datadir) + 1);
                $id = pathID($path);
            }
        }
        if ($id) {
            /** @var helper_plugin_move_rewrite|null $helper */
            $helper = $this->loadHelper('move_rewrite');
            if ($helper !== null) {
                $meta = $helper->getMoveMeta($id);
                if ($meta && ($meta['pages'] || $meta['media'])) {
                    $file = wikiFN($id, '', false);
                    if (is_writable($file)) {
                        $cache->depends['purge'] = true;
                    } else {
                        msg(
                            'Error: Page ' . hsc($id) .
                            ' needs to be rewritten because of page renames but is not writable.',
                            -1
                        );
                    }
                }
            }
        }
    }
}
