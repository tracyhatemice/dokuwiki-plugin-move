<?php

use dokuwiki\Extension\ActionPlugin;
use dokuwiki\Extension\Event;
use dokuwiki\Extension\EventHandler;

/**
 * Move Plugin Tree Loading Functionality
 *
 * @license    GPL 2 (http://www.gnu.org/licenses/gpl.html)
 * @author     Andreas Gohr <gohr@cosmocode.de>
 */
class action_plugin_move_tree extends ActionPlugin
{
    /**
     * Register event handlers.
     *
     * @param EventHandler $controller The plugin controller
     */
    public function register(EventHandler $controller)
    {
        $controller->register_hook('AJAX_CALL_UNKNOWN', 'BEFORE', $this, 'handle_ajax_call');
    }

    /**
     * Render a subtree
     *
     * @param Event $event
     * @param mixed $params
     */
    public function handle_ajax_call(Event $event, $params)
    {
        if ($event->data !== 'plugin_move_tree') {
            return;
        }
        $event->preventDefault();
        $event->stopPropagation();

        global $INPUT;

        if (!auth_ismanager()) {
            $this->denyAccess();
            return;
        }

        /** @var admin_plugin_move_tree|null $plugin */
        $plugin = plugin_load('admin', 'move_tree');
        if ($plugin === null) {
            if (!headers_sent()) {
                header('Content-Type: application/json');
                header('Cache-Control: private, no-store');
            }
            echo json_encode([]);
            return;
        }

        $ns = cleanID($INPUT->str('ns'));
        if ($INPUT->bool('is_media')) {
            $type = admin_plugin_move_tree::TYPE_MEDIA;
        } else {
            $type = admin_plugin_move_tree::TYPE_PAGES;
        }

        if (!headers_sent()) {
            header('Content-Type: application/json');
            header('Cache-Control: private, no-store');
        }

        $data = $plugin->tree($type, $ns, $ns);
        echo json_encode($data);
    }

    /**
     * Deny access with HTTP 403 (protected seam for tests).
     */
    protected function denyAccess(): void
    {
        if (!headers_sent()) {
            http_status(403);
        }
        if (!defined('DOKU_UNITTEST')) {
            exit;
        }
    }
}
