<?php

namespace dokuwiki\plugin\move\test;

use action_plugin_move_progress;
use action_plugin_move_rename;
use action_plugin_move_tree;
use admin_plugin_move_main;
use dokuwiki\Extension\Event;
use dokuwiki\Extension\EventHandler;
use dokuwiki\Remote\RemoteException;
use dokuwiki\Search\Indexer;
use dokuwiki\Search\MetadataSearch;
use DokuWikiTest;
use helper_plugin_move_handler;
use helper_plugin_move_op;
use helper_plugin_move_plan;
use helper_plugin_move_rewrite;
use remote_plugin_move;

/**
 * Security, hardening, and DokuWiki master / PHP 8.5 deprecation tests for the move plugin.
 *
 * @group plugin_move
 * @group plugins
 */
class HardeningTest extends DokuWikiTest
{
    protected $pluginsEnabled = ['move'];

    /** @var array<string, mixed> */
    private array $savedServer = [];
    /** @var mixed */
    private $savedUserinfo;
    /** @var mixed */
    private $savedAuthAcl;
    /** @var mixed */
    private $savedId;
    /** @var mixed */
    private $savedInfo;
    /** @var mixed */
    private $savedJsinfo;
    /** @var mixed */
    private $savedMsg;
    /** @var mixed */
    private $savedAct;

    public function setUp(): void
    {
        global $USERINFO, $AUTH_ACL, $ID, $INFO, $JSINFO, $MSG, $ACT;
        parent::setUp();

        $this->savedServer = $_SERVER;
        $this->savedUserinfo = $USERINFO;
        $this->savedAuthAcl = $AUTH_ACL;
        $this->savedId = $ID;
        $this->savedInfo = $INFO;
        $this->savedJsinfo = $JSINFO;
        $this->savedMsg = $MSG;
        $this->savedAct = $ACT;
    }

    public function tearDown(): void
    {
        global $USERINFO, $AUTH_ACL, $ID, $INFO, $JSINFO, $MSG, $ACT;

        helper_plugin_move_rewrite::removeAllLocks();
        $_SERVER = $this->savedServer;
        $USERINFO = $this->savedUserinfo;
        $AUTH_ACL = $this->savedAuthAcl;
        $ID = $this->savedId;
        $INFO = $this->savedInfo;
        $JSINFO = $this->savedJsinfo;
        $MSG = $this->savedMsg;
        $ACT = $this->savedAct;

        parent::tearDown();
    }

    /**
     * Run a callback while capturing PHP warnings/deprecations and DokuWiki dbg_deprecated() logs.
     *
     * @template T
     * @param callable(): T $callback
     * @return array{result: T, errors: string[]}
     */
    private function capturePhpErrors(callable $callback): array
    {
        $errors = [];
        set_error_handler(
            static function (int $severity, string $message, string $file, int $line) use (&$errors): bool {
                if (!(error_reporting() & $severity)) {
                    return false;
                }
                $errors[] = sprintf('[%d] %s (%s:%d)', $severity, $message, basename($file), $line);
                return true;
            },
            E_ALL
        );

        try {
            $result = $callback();
        } finally {
            restore_error_handler();
        }

        return ['result' => $result, 'errors' => $errors];
    }

    public function testPlanUnserializeDisallowsClassesAndHandlesCorruptOptionsAndEmptyMsg(): void
    {
        global $conf, $MSG;

        $optsFile = $conf['metadir'] . '/__move_opts';
        // Write a serialized object payload that must NOT instantiate classes
        io_saveFile($optsFile, serialize(['committed' => false, 'obj' => new \stdClass()]));

        try {
            $plan = new helper_plugin_move_plan();
            $obj = $plan->getOption('obj');
            $this->assertInstanceOf(\__PHP_Incomplete_Class::class, $obj);

            // Corrupt non-array serialized payload must fall back cleanly to defaults without warnings
            io_saveFile($optsFile, serialize('not-an-array'));
            $runCorrupt = $this->capturePhpErrors(static fn() => new helper_plugin_move_plan());
            $this->assertSame([], $runCorrupt['errors']);
            $this->assertFalse($runCorrupt['result']->isCommited());

            // build_log_line() on failure with empty $MSG must not emit undefined array key -1
            $MSG = [];
            $runLog = $this->capturePhpErrors(
                static fn() => $plan->build_log_line('P', 'ns:src', 'ns:dst', false)
            );
            $this->assertSame([], $runLog['errors']);
            $this->assertStringContainsString("\tfailed\t", $runLog['result']);
        } finally {
            @unlink($optsFile);
        }
    }

    public function testMovePageReleasesLocksWhenIndexRenameFails(): void
    {
        global $conf, $AUTH_ACL, $USERINFO, $INPUT;

        $conf['useacl'] = 1;
        $AUTH_ACL = ["*\t@ALL\t8"];
        $USERINFO = ['name' => 'Admin', 'mail' => 'a@example.com', 'grps' => ['admin']];
        $INPUT->server->set('REMOTE_USER', 'admin');

        // Save page WITHOUT indexing it so Indexer::renamePage() returns false ('page is not in index')
        saveWikiText('move_locktest:unindexed', 'Unindexed content', 'test');

        /** @var helper_plugin_move_op $op */
        $op = plugin_load('helper', 'move_op', true);
        $ok = $op->movePage('move_locktest:unindexed', 'move_locktest:renamed');

        $this->assertFalse($ok);
        $this->assertFalse(helper_plugin_move_rewrite::isLocked());
        $this->assertFalse(checklock('move_locktest:unindexed'));
        $this->assertFileDoesNotExist(wikiLockFN('move_locktest:unindexed'));
    }

    public function testRenameMetaValueMergesExistingTokenAndShortCircuitsSelfRename(): void
    {
        saveWikiText('move_merge:p1', '[[move_merge:oldtarget]]', 'test');
        saveWikiText('move_merge:p2', '[[move_merge:newtarget]]', 'test');
        $indexer = new Indexer();
        $indexer->addPage('move_merge:p1', true);
        $indexer->addPage('move_merge:p2', true);

        $op = new class extends helper_plugin_move_op {
            public function callRenameMetaValue(string $key, string $old, string $new): bool|string
            {
                return $this->renameMetaValue($key, $old, $new);
            }
        };

        $this->assertTrue($op->callRenameMetaValue('relation_references', 'move_merge:oldtarget', 'move_merge:newtarget'));

        $search = new MetadataSearch();
        $newVal = 'move_merge:newtarget';
        $mergedPages = $search->lookupKey('relation_references', $newVal);
        sort($mergedPages);
        $this->assertSame(['move_merge:p1', 'move_merge:p2'], $mergedPages);

        $oldVal = 'move_merge:oldtarget';
        $this->assertSame([], $search->lookupKey('relation_references', $oldVal));

        // Self-rename short-circuits cleanly and preserves index data
        $this->assertTrue($op->callRenameMetaValue('relation_references', 'move_merge:newtarget', 'move_merge:newtarget'));
        $afterSelf = $search->lookupKey('relation_references', $newVal);
        sort($afterSelf);
        $this->assertSame(['move_merge:p1', 'move_merge:p2'], $afterSelf);
    }

    public function testRemoteMsgToExceptionExtractsDokuWikiErrorMessages(): void
    {
        global $conf, $AUTH_ACL, $USERINFO, $INPUT;

        $conf['useacl'] = 1;
        $AUTH_ACL = ["*\t@ALL\t8"];
        $USERINFO = ['name' => 'Admin', 'mail' => 'a@example.com', 'grps' => ['admin']];
        $INPUT->server->set('REMOTE_USER', 'admin');

        /** @var remote_plugin_move $remote */
        $remote = plugin_load('remote', 'move', true);
        try {
            $remote->renamePage('move_remote:does_not_exist', 'move_remote:dst');
            $this->fail('Expected RemoteException for missing source page');
        } catch (RemoteException $e) {
            $this->assertNotSame('Unknown error', $e->getMessage());
            $this->assertNotSame('', trim($e->getMessage()));
        }
    }

    public function testHandlerAndRewriteRunWithoutPhp85OrDokuWikiDeprecations(): void
    {
        global $conf, $AUTH_ACL, $USERINFO, $INPUT;

        $conf['useacl'] = 1;
        $AUTH_ACL = ["*\t@ALL\t8"];
        $USERINFO = null;
        $INPUT->server->set('REMOTE_USER', '');

        saveWikiText('move_dep:page', '[[user@example.com]] {{move_dep:img.png}}', 'test');
        /** @var helper_plugin_move_rewrite $rewriter */
        $rewriter = plugin_load('helper', 'move_rewrite', true);
        $rewriter->setMoveMeta('move_dep:page', 'move_dep:img.png', 'move_dep:newimg.png', 'media');

        $run = $this->capturePhpErrors(
            static fn() => $rewriter->rewrite('move_dep:page', '[[user@example.com]] {{move_dep:img.png}}')
        );

        $this->assertSame([], $run['errors']);
        $this->assertSame('[[user@example.com]] {{move_dep:newimg.png}}', $run['result']);

        // Also ensure Doku_Handler_Parse_Media and PREG_PATTERN_VALID_EMAIL are not used in handler.php
        $handlerSrc = file_get_contents(__DIR__ . '/../helper/handler.php');
        $this->assertStringNotContainsString('Doku_Handler_Parse_Media', (string)$handlerSrc);
        $this->assertStringNotContainsString('PREG_PATTERN_VALID_EMAIL)', (string)$handlerSrc);
        $this->assertStringContainsString('MailUtils::PREG_PATTERN_VALID_EMAIL', (string)$handlerSrc);
    }

    public function testRenameAjaxEnforcesPostSectokAndDropsDeprecatedPagetools(): void
    {
        global $conf, $AUTH_ACL, $USERINFO, $INPUT, $INFO, $JSINFO, $ACT;

        $conf['useacl'] = 1;
        $AUTH_ACL = ["*\t@ALL\t8"];
        saveWikiText('move_csrf:src', 'Source content', 'test');
        (new Indexer())->addPage('move_csrf:src', true);

        /** @var action_plugin_move_rename $rename */
        $rename = plugin_load('action', 'move_rename', true);
        $rename->loadConfig();

        // Deprecated TEMPLATE_PAGETOOLS_DISPLAY hook must not be registered
        $controller = new class extends EventHandler {
            public function __construct()
            {
            }
        };
        $rename->register($controller);
        $this->assertFalse($controller->hasHandlerForEvent('TEMPLATE_PAGETOOLS_DISPLAY', 'BEFORE'));
        $this->assertTrue($controller->hasHandlerForEvent('MENU_ITEMS_ASSEMBLY', 'AFTER'));

        // renameOkay() with null $USERINFO and missing REMOTE_USER must return false without warnings
        $ACT = 'show';
        $USERINFO = null;
        $INPUT->server->remove('REMOTE_USER');
        $runAnon = $this->capturePhpErrors(static fn() => $rename->renameOkay('move_csrf:src'));
        $this->assertSame([], $runAnon['errors']);
        $this->assertFalse($runAnon['result']);

        // Logged-in user: handle_init() sets JSINFO['move_sectok'] when move_renameokay is true
        $INPUT->server->set('REMOTE_USER', 'alice');
        $USERINFO = ['name' => 'Alice', 'mail' => 'alice@example.com', 'grps' => ['user']];
        $INFO = ['id' => 'move_csrf:src'];
        $JSINFO = [];
        $rename->handle_init();
        $this->assertTrue($JSINFO['move_renameokay']);
        $this->assertSame(getSecurityToken(), $JSINFO['move_sectok'] ?? null);

        // GET request to plugin_move_rename must be rejected even with valid sectok
        $INPUT->server->set('REQUEST_METHOD', 'GET');
        $INPUT->set('id', 'move_csrf:src');
        $INPUT->set('newid', 'move_csrf:dst');
        $INPUT->set('sectok', getSecurityToken());
        $call = 'plugin_move_rename';
        ob_start();
        $rename->handle_ajax(new Event('AJAX_CALL_UNKNOWN', $call));
        $outGet = json_decode((string)ob_get_clean(), true);
        $this->assertIsString($outGet['error'] ?? null);
        $this->assertTrue(page_exists('move_csrf:src'));
        $this->assertFalse(page_exists('move_csrf:dst'));

        // POST request with invalid sectok must be rejected
        $INPUT->server->set('REQUEST_METHOD', 'POST');
        $INPUT->post->set('id', 'move_csrf:src');
        $INPUT->post->set('newid', 'move_csrf:dst');
        $INPUT->post->set('sectok', 'bad-token');
        ob_start();
        $rename->handle_ajax(new Event('AJAX_CALL_UNKNOWN', $call));
        $outBad = json_decode((string)ob_get_clean(), true);
        $this->assertIsString($outBad['error'] ?? null);
        $this->assertTrue(page_exists('move_csrf:src'));

        // Media manager AJAX with invalid sectok must return JSON error cleanly (no uncaught Exception)
        $mediaCall = 'plugin_move_rename_mediamanager';
        $INPUT->post->set('src', 'move_csrf:a.png');
        $INPUT->post->set('dst', 'move_csrf:b.png');
        $INPUT->post->set('sectok', 'bad-token');
        ob_start();
        $rename->handleAjaxMediaManager(new Event('AJAX_CALL_UNKNOWN', $mediaCall));
        $outMedia = json_decode((string)ob_get_clean(), true);
        $this->assertIsString($outMedia['error'] ?? null);
        $this->assertFalse($outMedia['success'] ?? true);

        // Media manager AJAX with valid sectok but missing dst must still return valid JSON error
        $INPUT->post->set('src', 'move_csrf:a.png');
        $INPUT->post->set('dst', '');
        $INPUT->post->set('sectok', getSecurityToken());
        ob_start();
        $rename->handleAjaxMediaManager(new Event('AJAX_CALL_UNKNOWN', $mediaCall));
        $outMissingDst = json_decode((string)ob_get_clean(), true);
        $this->assertIsArray($outMissingDst);
        $this->assertFalse($outMissingDst['success'] ?? true);
        $this->assertIsString($outMissingDst['error'] ?? null);

        // Failed nextStep() in handle_ajax must surface $plan->getLastError() and abort/unlock plan
        global $MSG;
        $MSG = [];
        saveWikiText('move_csrf:unindexed', 'Unindexed page', 'test');
        $INPUT->server->set('REQUEST_METHOD', 'POST');
        $INPUT->post->set('id', 'move_csrf:unindexed');
        $INPUT->post->set('newid', 'move_csrf:unindexed_dst');
        $INPUT->post->set('media', 0);
        $INPUT->post->set('sectok', getSecurityToken());
        ob_start();
        $rename->handle_ajax(new Event('AJAX_CALL_UNKNOWN', $call));
        $outFailed = json_decode((string)ob_get_clean(), true);
        $this->assertIsString($outFailed['error'] ?? null);
        $this->assertStringContainsString('page is not in index', $outFailed['error']);
        /** @var helper_plugin_move_plan $planAfter */
        $planAfter = plugin_load('helper', 'move_plan');
        $this->assertFalse($planAfter->isCommited());
        $this->assertFalse(helper_plugin_move_rewrite::isLocked());
    }

    public function testProgressAndTreeAjaxGuardUnauthenticatedAndRequirePostSectok(): void
    {
        global $conf, $USERINFO, $INPUT;

        $conf['useacl'] = 1;
        $USERINFO = null;
        $INPUT->server->remove('REMOTE_USER');

        $progress = new class extends action_plugin_move_progress {
            public bool $denied = false;

            public function getPluginName()
            {
                return 'move';
            }

            protected function denyAccess(): void
            {
                $this->denied = true;
            }
        };

        $tree = new class extends action_plugin_move_tree {
            public bool $denied = false;

            public function getPluginName()
            {
                return 'move';
            }

            protected function denyAccess(): void
            {
                $this->denied = true;
            }
        };

        // Unauthenticated requests must deny cleanly with zero PHP 8.5 warnings
        $callP = 'plugin_move_progress';
        $runP = $this->capturePhpErrors(static function () use ($progress, $callP): void {
            $c = $callP;
            $progress->handle_ajax(new Event('AJAX_CALL_UNKNOWN', $c));
        });
        $this->assertSame([], $runP['errors']);
        $this->assertTrue($progress->denied);

        $callT = 'plugin_move_tree';
        $runT = $this->capturePhpErrors(static function () use ($tree, $callT): void {
            $c = $callT;
            $tree->handle_ajax_call(new Event('AJAX_CALL_UNKNOWN', $c), null);
        });
        $this->assertSame([], $runT['errors']);
        $this->assertTrue($tree->denied);

        // Manager user sending GET to plugin_move_progress must still be denied (POST + sectok required)
        $conf['superuser'] = '@admin';
        $INPUT->server->set('REMOTE_USER', 'boss');
        $USERINFO = ['name' => 'Boss', 'mail' => 'b@example.com', 'grps' => ['admin']];
        $INPUT->server->set('REQUEST_METHOD', 'GET');
        $progress->denied = false;
        $c = $callP;
        $progress->handle_ajax(new Event('AJAX_CALL_UNKNOWN', $c));
        $this->assertTrue($progress->denied);

        // Manager user sending POST with invalid sectok must also be denied
        $INPUT->server->set('REQUEST_METHOD', 'POST');
        $INPUT->post->set('sectok', 'invalid-token');
        $progress->denied = false;
        $c = $callP;
        $progress->handle_ajax(new Event('AJAX_CALL_UNKNOWN', $c));
        $this->assertTrue($progress->denied);
    }

    public function testAdminMainRequiresPostSectokFixesPagesTypeAndUsesModernForm(): void
    {
        global $conf, $ID, $INPUT, $USERINFO, $AUTH_ACL;

        $conf['useacl'] = 1;
        $AUTH_ACL = ["*\t@ALL\t8"];
        $conf['superuser'] = '@admin';
        $INPUT->server->set('REMOTE_USER', 'boss');
        $USERINFO = ['name' => 'Boss', 'mail' => 'b@example.com', 'grps' => ['admin']];

        saveWikiText('move_admin_src:p1', 'Page 1', 'test');
        (new Indexer())->addPage('move_admin_src:p1', true);
        $ID = 'move_admin_src:p1';

        /** @var admin_plugin_move_main $admin */
        $admin = plugin_load('admin', 'move_main', true);
        /** @var helper_plugin_move_plan $plan */
        $plan = plugin_load('helper', 'move_plan');
        $plan->abort();

        try {
            // GET request must NOT commit a plan
            $INPUT->server->set('REQUEST_METHOD', 'GET');
            $INPUT->set('class', 'namespace');
            $INPUT->set('type', 'pages');
            $INPUT->set('dst', 'move_admin_dst');
            $INPUT->set('sectok', getSecurityToken());
            $admin->handle();
            $this->assertFalse($plan->isCommited());

            // POST request with invalid sectok must NOT commit a plan
            $INPUT->server->set('REQUEST_METHOD', 'POST');
            $INPUT->post->set('class', 'namespace');
            $INPUT->post->set('type', 'pages');
            $INPUT->post->set('dst', 'move_admin_dst');
            $INPUT->post->set('sectok', 'invalid-token');
            $admin->handle();
            $this->assertFalse($plan->isCommited());

            // Valid POST + sectok with type='pages' (what the form submits!) MUST commit page namespace move
            $INPUT->server->set('REQUEST_METHOD', 'POST');
            $INPUT->post->set('class', 'namespace');
            $INPUT->post->set('type', 'pages');
            $INPUT->post->set('dst', 'move_admin_dst');
            $INPUT->post->set('sectok', getSecurityToken());
            $admin->handle();
            $this->assertTrue($plan->isCommited());
            $this->assertSame(1, $plan->getOption('pages_all'));
            $preview = $plan->previewHTML();
            $this->assertStringContainsString('move_admin_src:p1', $preview);
            $this->assertStringContainsString('move_admin_dst:p1', $preview);

            // Progress HTML uses dokuwiki\Form\Form with sectok, preserves control classes, and escapes lasterror
            $plan->setOption('lasterror', '<script>alert(1)</script>');
            ob_start();
            $admin->html();
            $progressHtml = (string)ob_get_clean();
            $this->assertStringContainsString('name="sectok"', $progressHtml);
            $this->assertStringContainsString('ctlfrm-start', $progressHtml);
            $this->assertStringContainsString('ctl-continue', $progressHtml);
            $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $progressHtml);
            $this->assertStringNotContainsString('<script>alert(1)</script>', $progressHtml);

            // Unrecognized ctl on committed plan must not increment lock count
            $lockfile = $conf['lockdir'] . '/' . helper_plugin_move_rewrite::LOCKFILENAME;
            $lockBefore = file_exists($lockfile) ? (int)file_get_contents($lockfile) : 0;
            $INPUT->post->set('ctl', 'unknown_action');
            $INPUT->post->set('sectok', getSecurityToken());
            $admin->handle();
            $lockAfter = file_exists($lockfile) ? (int)file_get_contents($lockfile) : 0;
            $this->assertSame($lockBefore, $lockAfter);

            // Abort via POST + sectok
            $INPUT->post->set('ctl', 'abort');
            $INPUT->post->set('sectok', getSecurityToken());
            $admin->handle();
            $this->assertFalse($plan->isCommited());

            // Simple form HTML uses dokuwiki\Form\Form with sectok, preserved JS classes, and escapes $ID
            $conf['userewrite'] = 0;
            $ID = 'move_admin_src:p1"<b>xss</b>';
            ob_start();
            $admin->html();
            $formHtml = (string)ob_get_clean();
            $this->assertStringContainsString('class="plugin_move_form doku_form"', $formHtml);
            $this->assertStringContainsString('name="sectok"', $formHtml);
            $this->assertStringContainsString('click-page', $formHtml);
            $this->assertStringContainsString('click-ns', $formHtml);
            $this->assertStringNotContainsString('&amp;amp;', $formHtml);
            $this->assertStringNotContainsString('<b>xss</b>', $formHtml);
            $this->assertStringContainsString('&lt;b&gt;xss&lt;/b&gt;', $formHtml);

            // admin/main.php must not reference deprecated Doku_Form
            $mainSrc = file_get_contents(__DIR__ . '/../admin/main.php');
            $this->assertStringNotContainsString('Doku_Form', (string)$mainSrc);
        } finally {
            $plan->abort();
        }
    }
}
