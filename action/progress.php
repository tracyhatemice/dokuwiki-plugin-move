<?php

use dokuwiki\Extension\ActionPlugin;
use dokuwiki\Extension\Event;
use dokuwiki\Extension\EventHandler;

/**
 * Move Plugin AJAX handler to step through a move plan
 *
 * @license    GPL 2 (http://www.gnu.org/licenses/gpl.html)
 * @author     Andreas Gohr <gohr@cosmocode.de>
 */
class action_plugin_move_progress extends ActionPlugin
{
    /**
     * Register event handlers.
     *
     * @param EventHandler $controller The plugin controller
     */
    public function register(EventHandler $controller)
    {
        $controller->register_hook('AJAX_CALL_UNKNOWN', 'BEFORE', $this, 'handle_ajax');
    }

    /**
     * Step up
     *
     * @param Event $event
     */
    public function handle_ajax(Event $event)
    {
        if ($event->data !== 'plugin_move_progress') {
            return;
        }
        $event->preventDefault();
        $event->stopPropagation();

        global $INPUT;

        if (
            !auth_ismanager() ||
            strtoupper($INPUT->server->str('REQUEST_METHOD')) !== 'POST' ||
            !checkSecurityToken($INPUT->post->str('sectok'))
        ) {
            $this->denyAccess();
            return;
        }

        $return = [
            'error' => '',
            'complete' => false,
            'progress' => 0,
        ];

        /** @var helper_plugin_move_plan|null $plan */
        $plan = plugin_load('helper', 'move_plan');

        if ($plan === null || !$plan->isCommited()) {
            // There is no plan. Something went wrong
            $return['complete'] = true;
        } else {
            $todo = $plan->nextStep($INPUT->post->bool('skip'));
            $return['progress'] = $plan->getProgress();
            $return['error'] = $plan->getLastError();
            if ($todo === 0) {
                $return['complete'] = true;
            }
        }

        if (!headers_sent()) {
            header('Content-Type: application/json');
            header('Cache-Control: private, no-store');
        }
        echo json_encode($return);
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
