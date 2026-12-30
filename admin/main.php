<?php

use dokuwiki\Extension\AdminPlugin;
use dokuwiki\Form\Form;

/**
 * Plugin : Move
 *
 * @license    GPL 2 (http://www.gnu.org/licenses/gpl.html)
 * @author     Michael Hamann <michael@content-space.de>
 * @author     Gary Owen
 */
class admin_plugin_move_main extends AdminPlugin
{
    /** @var helper_plugin_move_plan $plan */
    protected $plan;

    public function __construct()
    {
        $this->plan = plugin_load('helper', 'move_plan');
    }

    /**
     * @param string $language
     * @return string
     */
    public function getMenuText($language)
    {
        $label = $this->getLang('menu');
        if ($this->plan->isCommited()) {
            $label .= ' ' . $this->getLang('inprogress');
        }
        return $label;
    }

    /**
     * Get the sort number that defines the position in the admin menu.
     *
     * @return int The sort number
     */
    public function getMenuSort()
    {
        return 1011;
    }

    /**
     * If this admin plugin is for admins only
     *
     * @return bool false
     */
    public function forAdminOnly()
    {
        return false;
    }

    /**
     * Handle the input
     */
    public function handle()
    {
        global $INPUT;

        if (
            strtoupper($INPUT->server->str('REQUEST_METHOD')) !== 'POST' ||
            !checkSecurityToken($INPUT->post->str('sectok'))
        ) {
            return;
        }

        // create a new plan if possible and sufficient data was given
        $this->createPlanFromInput();

        // handle workflow button presses
        if ($this->plan->isCommited()) {
            switch ($INPUT->post->str('ctl')) {
                case 'continue':
                    $this->plan->nextStep();
                    break;
                case 'skip':
                    $this->plan->nextStep(true);
                    break;
                case 'abort':
                    $this->plan->abort();
                    break;
            }
        }
    }

    /**
     * Display the interface
     */
    public function html()
    {
        // decide what to do based on the plan's state
        if ($this->plan->isCommited()) {
            $this->GUI_progress();
        } else {
            // display form
            $this->GUI_simpleForm();
        }
    }

    /**
     * Get input variables and create a move plan from them
     *
     * @return bool
     */
    protected function createPlanFromInput()
    {
        global $INPUT;
        global $ID;

        if ($this->plan->isCommited()) {
            return false;
        }

        $this->plan->setOption('autoskip', $INPUT->post->bool('autoskip'));
        $this->plan->setOption('autorewrite', $INPUT->post->bool('autorewrite'));

        if ($ID && $INPUT->post->has('dst')) {
            // input came from form
            $dst = trim($INPUT->post->str('dst'));
            if ($dst === '') {
                msg($this->getLang('nodst'), -1);
                return false;
            }

            if ($INPUT->post->str('class') === 'namespace') {
                $src = getNS((string)$ID);
            } else {
                $src = (string)$ID;
            }

            if ($dst === $src) {
                msg(sprintf($this->getLang('notchanged'), hsc($src)), -1);
                return false;
            }

            if ($INPUT->post->str('class') === 'namespace') {
                $type = $INPUT->post->str('type');
                if ($type === 'both') {
                    $this->plan->addPageNamespaceMove($src, $dst);
                    $this->plan->addMediaNamespaceMove($src, $dst);
                } elseif ($type === 'pages' || $type === 'page') {
                    $this->plan->addPageNamespaceMove($src, $dst);
                } elseif ($type === 'media') {
                    $this->plan->addMediaNamespaceMove($src, $dst);
                }
            } else {
                $this->plan->addPageMove($src, $dst);
            }
            $this->plan->commit();
            return true;
        } elseif ($INPUT->post->has('json')) {
            // input came via JSON from tree manager
            $data = json_decode($INPUT->post->str('json'), true);
            if (!is_array($data)) {
                return false;
            }

            foreach ($data as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $entryClass = (string)($entry['class'] ?? '');
                $entryType = (string)($entry['type'] ?? '');
                $entrySrc = (string)($entry['src'] ?? '');
                $entryDst = (string)($entry['dst'] ?? '');

                if ($entryClass === 'ns') {
                    if ($entryType === 'page' || $entryType === 'pages') {
                        $this->plan->addPageNamespaceMove($entrySrc, $entryDst);
                    } elseif ($entryType === 'media') {
                        $this->plan->addMediaNamespaceMove($entrySrc, $entryDst);
                    }
                } elseif ($entryClass === 'doc') {
                    if ($entryType === 'page') {
                        $this->plan->addPageMove($entrySrc, $entryDst);
                    } elseif ($entryType === 'media') {
                        $this->plan->addMediaMove($entrySrc, $entryDst);
                    }
                }
            }

            $this->plan->commit();
            return true;
        }

        return false;
    }

    /**
     * Display the simple move form
     */
    protected function GUI_simpleForm()
    {
        global $ID;

        echo $this->locale_xhtml('move');

        $treelink = wl((string)$ID, ['do' => 'admin', 'page' => 'move_tree'], false, '&');
        echo '<p id="plugin_move__treelink">';
        printf($this->getLang('treelink'), hsc($treelink));
        echo '</p>';

        $form = new Form([
            'action' => wl((string)$ID, '', false, '&'),
            'method' => 'post',
            'class' => 'plugin_move_form',
        ]);
        $form->setHiddenField('page', 'move_main');
        $form->setHiddenField('id', (string)$ID);

        $form->addFieldsetOpen($this->getLang('legend'));

        $form->addTagOpen('label')->addClass('block radio click-page');
        $form->addRadioButton('class')->val('page')->attr('checked', 'checked')->useInput(false);
        $form->addHTML(' <span>' . hsc($this->getLang('movepage')) . ' <code>' . hsc((string)$ID) . '</code></span>');
        $form->addTagClose('label');

        $form->addTagOpen('label')->addClass('block radio click-ns');
        $form->addRadioButton('class')->val('namespace')->useInput(false);
        $form->addHTML(
            ' <span>' . hsc($this->getLang('movens')) . ' <code>' . hsc(getNS((string)$ID)) . '</code></span>'
        );
        $form->addTagClose('label');

        $form->addTextInput('dst', $this->getLang('dst'))
            ->val((string)$ID)
            ->addClass('block indent')
            ->useInput(false);

        $dropdown = $form->addDropdown(
            'type',
            [
                'pages' => $this->getLang('move_pages'),
                'media' => $this->getLang('move_media'),
                'both' => $this->getLang('move_media_and_pages'),
            ],
            $this->getLang('content_to_move')
        )
            ->val('both')
            ->useInput(false);
        $dropdown->getLabel()->addClass('block indent select');

        $cbSkip = $form->addCheckbox('autoskip', $this->getLang('autoskip'))
            ->val('1')
            ->addClass('block')
            ->useInput(false);
        if ($this->getConf('autoskip')) {
            $cbSkip->attr('checked', 'checked');
        }

        $cbRewrite = $form->addCheckbox('autorewrite', $this->getLang('autorewrite'))
            ->val('1')
            ->addClass('block')
            ->useInput(false);
        if ($this->getConf('autorewrite')) {
            $cbRewrite->attr('checked', 'checked');
        }

        $form->addButton('do[admin]', $this->getLang('btn_start'))->attr('type', 'submit');
        $form->addFieldsetClose();

        echo $form->toHTML();
    }

    /**
     * Display the GUI while the move progresses
     */
    protected function GUI_progress()
    {
        echo '<div id="plugin_move__progress">';

        echo $this->locale_xhtml('progress');

        $progress = $this->plan->getProgress();

        if (!$this->plan->inProgress()) {
            echo '<div id="plugin_move__preview">';
            echo '<p>';
            echo '<strong>' . hsc($this->getLang('intro')) . '</strong> ';
            echo '<span>' . hsc($this->getLang('preview')) . '</span>';
            echo '</p>';
            echo $this->plan->previewHTML();
            echo '</div>';
        }

        $progressStr = hsc((string)$progress);
        echo '<div class="progress" data-progress="' . $progressStr . '">' . $progressStr . '%</div>';

        echo '<div class="output">';
        if ($this->plan->getLastError()) {
            echo '<div class="error">' . hsc((string)$this->plan->getLastError()) . '</div>';
        } elseif ($this->plan->inProgress()) {
            echo '<div class="info">' . hsc($this->getLang('inexecution')) . '</div>';
        }
        echo '</div>';

        // display all buttons but toggle visibility according to state
        echo '<p></p>';
        echo '<div class="controls">';
        echo '<img src="' . hsc(DOKU_BASE) . 'lib/images/throbber.gif" class="hide" />';
        $this->btn('start', !$this->plan->inProgress());
        $this->btn('retry', (bool)$this->plan->getLastError());
        $this->btn('skip', (bool)$this->plan->getLastError());
        $this->btn('continue', $this->plan->inProgress() && !$this->plan->getLastError());
        $this->btn('abort');
        echo '</div>';

        echo '</div>';
    }

    /**
     * Display a move workflow button
     *
     * continue, start, retry - continue next steps
     * abort - abort the whole move
     * skip - skip error and continue
     *
     * @param string $control
     * @param bool $show should this control be visible?
     */
    protected function btn($control, $show = true)
    {
        global $ID;

        $skip = 0;
        $label = $this->getLang('btn_' . $control);
        $id = $control;
        if ($control === 'start') {
            $control = 'continue';
        }
        if ($control === 'retry') {
            $control = 'continue';
            $skip = 0;
        }

        $class = 'move__control ctlfrm-' . $id;
        if (!$show) {
            $class .= ' hide';
        }

        $form = new Form([
            'action' => wl((string)$ID, '', false, '&'),
            'method' => 'post',
            'class' => $class,
        ]);
        $form->setHiddenField('page', 'move_main');
        $form->setHiddenField('id', (string)$ID);
        $form->setHiddenField('ctl', $control);
        $form->setHiddenField('skip', (string)$skip);
        $form->addButton('do[admin]', $label)
            ->attr('type', 'submit')
            ->addClass('btn ctl-' . $control);
        echo $form->toHTML();
    }
}
