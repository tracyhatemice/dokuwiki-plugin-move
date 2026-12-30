<?php

use dokuwiki\Extension\ActionPlugin;
use dokuwiki\Extension\Event;
use dokuwiki\Extension\EventHandler;
use dokuwiki\plugin\move\MenuItem;

/**
 * Move Plugin Page Rename Functionality
 *
 * @license    GPL 2 (http://www.gnu.org/licenses/gpl.html)
 * @author     Andreas Gohr <gohr@cosmocode.de>
 */
class action_plugin_move_rename extends ActionPlugin
{
    /**
     * Register event handlers.
     *
     * @param EventHandler $controller The plugin controller
     */
    public function register(EventHandler $controller)
    {
        $controller->register_hook('DOKUWIKI_STARTED', 'AFTER', $this, 'handle_init');
        $controller->register_hook('MENU_ITEMS_ASSEMBLY', 'AFTER', $this, 'addsvgbutton', []);
        $controller->register_hook('AJAX_CALL_UNKNOWN', 'BEFORE', $this, 'handle_ajax');
        $controller->register_hook('AJAX_CALL_UNKNOWN', 'BEFORE', $this, 'handleAjaxMediaManager');
    }

    /**
     * Set JavaScript info if renaming of current page is possible
     */
    public function handle_init()
    {
        global $JSINFO;
        global $INFO;
        global $INPUT;
        global $USERINFO;

        if (isset($INFO['id'])) {
            $JSINFO['move_renameokay'] = $this->renameOkay($INFO['id']);
        } else {
            $JSINFO['move_renameokay'] = false;
        }

        if ($JSINFO['move_renameokay']) {
            $JSINFO['move_sectok'] = getSecurityToken();
        }

        $JSINFO['move_allowrename'] = auth_isMember(
            $this->getConf('allowrename'),
            $INPUT->server->str('REMOTE_USER'),
            is_array($USERINFO) ? (array)($USERINFO['grps'] ?? []) : []
        );
    }

    /**
     * Add 'rename' button to page tools (SVG-based menu mechanism)
     *
     * @param Event $event
     */
    public function addsvgbutton(Event $event)
    {
        global $INFO, $JSINFO;
        if (
            ($event->data['view'] ?? '') !== 'page' ||
            !$this->getConf('pagetools_integration') ||
            empty($JSINFO['move_renameokay'])
        ) {
            return;
        }
        if (empty($INFO['exists'])) {
            return;
        }
        array_splice($event->data['items'], -1, 0, [new MenuItem()]);
    }

    /**
     * Rename a single page
     *
     * This creates a plan and executes it right away. If the user selected to move media with the page,
     * all media files used in the original page that are located in the same namespace are moved with the page
     * to the new namespace.
     *
     * @param Event $event
     */
    public function handle_ajax(Event $event)
    {
        if ($event->data !== 'plugin_move_rename') {
            return;
        }
        $event->preventDefault();
        $event->stopPropagation();

        global $MSG;
        global $INPUT;

        $this->sendJsonHeaders();

        if (
            strtoupper($INPUT->server->str('REQUEST_METHOD')) !== 'POST' ||
            !checkSecurityToken($INPUT->post->str('sectok'))
        ) {
            echo json_encode(['error' => $this->getLang('cantrename')]);
            return;
        }

        $src = cleanID($INPUT->post->str('id'));
        $dst = cleanID($INPUT->post->str('newid'));
        $doMedia = $INPUT->post->bool('media');

        if (!$this->renameOkay($src)) {
            echo json_encode(['error' => $this->getLang('cantrename')]);
            return;
        }

        if (!$dst || $dst === $src) {
            echo json_encode(['error' => $this->getLang('nodst')]);
            return;
        }

        /** @var helper_plugin_move_plan|null $plan */
        $plan = plugin_load('helper', 'move_plan');
        if ($plan === null || $plan->isCommited()) {
            echo json_encode(['error' => $this->getLang('cantrename')]);
            return;
        }
        $plan->setOption('autorewrite', true);
        $plan->addPageMove($src, $dst); // add the page move to the plan

        if ($doMedia) { // move media with the page?
            $srcNS = getNS($src);
            $dstNS = getNS($dst);
            $srcNSLen = strlen($srcNS);
            // we don't do this for root namespace or if namespace hasn't changed
            if ($srcNS !== '' && $srcNS !== $dstNS) {
                $media = p_get_metadata($src, 'relation media');
                if (is_array($media)) {
                    foreach ($media as $file => $exists) {
                        if (!$exists) {
                            continue;
                        }
                        $mediaNS = getNS($file);
                        if ($mediaNS === $srcNS) {
                            $plan->addMediaMove($file, $dstNS . substr($file, $srcNSLen));
                        }
                    }
                }
            }
        }

        $planCommitted = false;
        try {
            // commit and execute the plan
            if (!$plan->commit()) {
                $plan->abort();
                throw new \Exception('Move plan failed');
            }
            $planCommitted = true;
            do {
                $next = $plan->nextStep();
                if ($next === false) {
                    throw new \Exception('Move plan failed');
                }
            } while ($next > 0);
            echo json_encode(['redirect_url' => wl($dst, '', true, '&')]);
        } catch (\Exception $e) {
            $lastError = $plan->getLastError();
            if ($planCommitted) {
                $plan->abort();
            }
            if (is_string($lastError) && $lastError !== '') {
                $error = $lastError;
            } elseif (isset($MSG[0]['msg']) && is_string($MSG[0]['msg'])) {
                $error = $MSG[0]['msg'];
            } else {
                $error = $this->getLang('cantrename') . ' ' . $e->getMessage();
            }
            echo json_encode(['error' => $error]);
        }
    }

    /**
     * Handle media renames in media manager
     *
     * @param Event $event
     * @return void
     */
    public function handleAjaxMediaManager(Event $event)
    {
        if ($event->data !== 'plugin_move_rename_mediamanager') {
            return;
        }

        $event->preventDefault();
        $event->stopPropagation();

        global $INPUT;
        global $MSG;
        global $USERINFO;

        $this->sendJsonHeaders();

        if (
            strtoupper($INPUT->server->str('REQUEST_METHOD')) !== 'POST' ||
            !checkSecurityToken($INPUT->post->str('sectok'))
        ) {
            echo json_encode(['success' => false, 'error' => $this->getLang('notallowed')]);
            return;
        }

        $src = cleanID($INPUT->post->str('src'));
        $dst = cleanID($INPUT->post->str('dst'));

        /** @var helper_plugin_move_op|null $moveOperator */
        $moveOperator = plugin_load('helper', 'move_op');
        if ($moveOperator === null) {
            echo json_encode(['success' => false, 'error' => $this->getLang('notallowed')]);
            return;
        }

        if ($src && $dst) {
            $response = [];

            // check user/group restrictions
            if (
                !auth_isMember(
                    $this->getConf('allowrename'),
                    $INPUT->server->str('REMOTE_USER'),
                    is_array($USERINFO) ? (array)($USERINFO['grps'] ?? []) : []
                )
            ) {
                $response['success'] = false;
                $response['error'] = $this->getLang('notallowed');
                echo json_encode($response);
                return;
            }

            $response['success'] = $moveOperator->moveMedia($src, $dst);

            if ($response['success']) {
                $ns = getNS($dst);
                $response['redirect_url'] = wl($dst, ['do' => 'media', 'ns' => $ns], true, '&');
            } else {
                $response['error'] = sprintf($this->getLang('mediamoveerror'), $src);
                if (isset($MSG) && is_array($MSG)) {
                    foreach ($MSG as $msg) {
                        if (isset($msg['msg'])) {
                            $response['error'] .= ' ' . $msg['msg'];
                        }
                    }
                }
            }

            echo json_encode($response);
        } else {
            echo json_encode(['success' => false, 'error' => $this->getLang('nodst')]);
        }
    }

    /**
     * Determines if it would be okay to show a rename page button for the given page and current user
     *
     * @param string $id
     * @return bool
     */
    public function renameOkay($id)
    {
        global $conf;
        global $ACT;
        global $USERINFO;
        global $INPUT;

        if (!($ACT === 'show' || empty($ACT))) {
            return false;
        }
        if (!page_exists($id)) {
            return false;
        }
        if (auth_quickaclcheck($id) < AUTH_EDIT) {
            return false;
        }
        if (checklock($id) !== false || @file_exists(wikiLockFN($id))) {
            return false;
        }
        if (empty($conf['useacl'])) {
            return true;
        }
        $user = $INPUT->server->str('REMOTE_USER');
        if ($user === '') {
            return false;
        }
        $groups = is_array($USERINFO) ? (array)($USERINFO['grps'] ?? []) : [];
        if (!auth_isMember($this->getConf('allowrename'), $user, $groups)) {
            return false;
        }

        return true;
    }

    /**
     * Use this in your template to add a simple "move this page" link
     *
     * Alternatively give anything the class "plugin_move_page" - it will automatically be hidden and shown and
     * trigger the page move dialog.
     */
    public function tpl()
    {
        echo '<a href="" class="plugin_move_page">';
        echo hsc($this->getLang('renamepage'));
        echo '</a>';
    }

    /**
     * Emit standard JSON and non-cacheable response headers.
     */
    protected function sendJsonHeaders(): void
    {
        if (!headers_sent()) {
            header('Content-Type: application/json');
            header('Cache-Control: private, no-store');
        }
    }
}
