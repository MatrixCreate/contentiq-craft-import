<?php

namespace matrixcreate\contentiqimporter;

use Craft;
use craft\base\Plugin;
use craft\elements\Entry;
use craft\events\DefineHtmlEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\web\UrlManager;
use craft\base\Element;
use craft\base\Model;
use craft\db\Query;
use craft\events\RegisterUserPermissionsEvent;
use craft\helpers\Html;
use craft\helpers\UrlHelper;
use craft\services\UserPermissions;
use matrixcreate\contentiqimporter\models\Settings;
use matrixcreate\contentiqimporter\services\CardsService;
use matrixcreate\contentiqimporter\services\AssetRekeyService;
use matrixcreate\contentiqimporter\services\ContentIQApiService;
use matrixcreate\contentiqimporter\services\GlobalsImportService;
use matrixcreate\contentiqimporter\services\ImageImportService;
use matrixcreate\contentiqimporter\services\ImportService;
use matrixcreate\contentiqimporter\services\LinkSweepService;
use matrixcreate\contentiqimporter\services\MatrixBuilder;
use matrixcreate\contentiqimporter\services\NodesRenderer;
use matrixcreate\contentiqimporter\services\RedirectService;
use matrixcreate\contentiqimporter\services\SyncLockService;
use matrixcreate\contentiqimporter\services\SyncPlanner;
use matrixcreate\contentiqimporter\services\SyncRunService;
use yii\base\Event;

/**
 * ContentIQ plugin.
 *
 * @property-read ContentIQApiService $api
 * @property-read CardsService $cards
 * @property-read GlobalsImportService $globals
 * @property-read ImageImportService $images
 * @property-read ImportService $imports
 * @property-read LinkSweepService $linkSweep
 * @property-read SyncLockService $locks
 * @property-read MatrixBuilder $matrixBuilder
 * @property-read NodesRenderer $nodes
 * @property-read RedirectService $redirects
 * @property-read SyncPlanner $planner
 * @property-read SyncRunService $syncRuns
 * @property-read Settings $settings
 *
 * @author Matrix Create <hello@matrixcreate.com>
 * @since 1.0.0
 */
class ContentIQImporter extends Plugin
{
    // Constants
    // =========================================================================

    /** @var string */
    public const VERSION = '1.48.1';

    // Static Properties
    // =========================================================================

    /** @var ContentIQImporter|null */
    public static ?ContentIQImporter $plugin = null;

    // Public Properties
    // =========================================================================

    /**
     * @var bool
     */
    public bool $hasCpSection = true;

    /**
     * @var bool
     */
    public bool $hasCpSettings = true;

    /**
     * @var string
     */
    public string $schemaVersion = '1.8.0';

    // Public Methods
    // =========================================================================

    /**
     * @inheritdoc
     */
    public function init(): void
    {
        parent::init();

        self::$plugin = $this;

        $this->setComponents([
            'api' => ContentIQApiService::class,
            'assetRekey' => AssetRekeyService::class,
            'cards' => CardsService::class,
            'globals' => GlobalsImportService::class,
            'images' => ImageImportService::class,
            'imports' => ImportService::class,
            'linkSweep' => LinkSweepService::class,
            'locks' => SyncLockService::class,
            'matrixBuilder' => MatrixBuilder::class,
            'nodes' => NodesRenderer::class,
            'redirects' => RedirectService::class,
            'planner' => SyncPlanner::class,
            'syncRuns' => SyncRunService::class,
        ]);

        $this->_registerCpRoutes();
        $this->_registerEntrySidebar();
        $this->_registerPermissions();

        Craft::info(
            Craft::t('contentiq-importer', '{name} plugin loaded', ['name' => $this->name]),
            __METHOD__,
        );
    }

    /**
     * @inheritdoc
     */
    public function getCpNavItem(): ?array
    {
        $item = parent::getCpNavItem();

        $item['label'] = 'ContentiQ';
        $item['icon']  = 'copyright';

        return $item;
    }

    // Protected Methods
    // =========================================================================

    /**
     * @inheritdoc
     */
    protected function createSettingsModel(): ?Model
    {
        return new Settings();
    }

    /**
     * @inheritdoc
     */
    protected function settingsHtml(): ?string
    {
        return Craft::$app->view->renderTemplate(
            'contentiq-importer/_cp/settings',
            ['settings' => $this->getSettings()],
        );
    }

    // Private Methods
    // =========================================================================

    /**
     * Registers CP URL rules.
     *
     * @return void
     */
    private function _registerCpRoutes(): void
    {
        Event::on(
            UrlManager::class,
            UrlManager::EVENT_REGISTER_CP_URL_RULES,
            function (RegisterUrlRulesEvent $event) {
                $event->rules['contentiq-importer']                         = 'contentiq-importer/cp/index';
                $event->rules['contentiq-importer/history']                 = 'contentiq-importer/cp/history';
                $event->rules['contentiq-importer/mappings']                = 'contentiq-importer/cp/mappings';
                $event->rules['contentiq-importer/upload']                  = 'contentiq-importer/cp/upload';
                $event->rules['contentiq-importer/preview']                 = 'contentiq-importer/cp/preview';
                $event->rules['contentiq-importer/import']                  = 'contentiq-importer/cp/run-import';
                $event->rules['contentiq-importer/result/<runId:\d+>']      = 'contentiq-importer/cp/result';
                $event->rules['contentiq-importer/sync']                    = 'contentiq-importer/cp/sync';
                $event->rules['contentiq-importer/sync/run']                = 'contentiq-importer/cp/run-sync';
                $event->rules['contentiq-importer/sync/status']             = 'contentiq-importer/cp/sync-status';
                $event->rules['contentiq-importer/sync/resume']             = 'contentiq-importer/cp/resume-run';
                $event->rules['contentiq-importer/sync/result/<runId:\d+>'] = 'contentiq-importer/cp/sync-result';
                $event->rules['contentiq-importer/widget-sync']             = 'contentiq-importer/cp/widget-sync';
                $event->rules['contentiq-importer/clear-notes']           = 'contentiq-importer/cp/clear-notes';
                $event->rules['contentiq-importer/toggle-lock']           = 'contentiq-importer/cp/toggle-lock';
            },
        );
    }

    /**
     * Registers the CP user permission gating every mutating ContentIQ action
     * (uploads, imports, syncs, lock toggles). Only actionMappings/
     * actionSaveMappings stay admin-only — those write project config.
     *
     * @return void
     */
    private function _registerPermissions(): void
    {
        Event::on(
            UserPermissions::class,
            UserPermissions::EVENT_REGISTER_PERMISSIONS,
            static function (RegisterUserPermissionsEvent $event) {
                $event->permissions[] = [
                    'heading' => 'ContentiQ Importer',
                    'permissions' => [
                        'contentiq-importer:sync' => [
                            'label' => Craft::t('contentiq-importer', 'Run ContentiQ sync and imports'),
                        ],
                    ],
                ];
            },
        );
    }

    /**
     * Appends a ContentIQ sync widget to the entry edit screen sidebar.
     *
     * Uses Entry::EVENT_DEFINE_SIDEBAR_HTML (fires on every entry edit screen
     * render). The handler appends to $event->html — never replaces it.
     *
     * Only renders when the entry has been saved (has an id and a slug).
     *
     * @return void
     */
    private function _registerEntrySidebar(): void
    {
        Event::on(
            Entry::class,
            Element::EVENT_DEFINE_SIDEBAR_HTML,
            static function (DefineHtmlEvent $event) {
                /** @var Entry $entry */
                $entry = $event->sender;

                if (!$entry->id || !$entry->slug) {
                    return;
                }

                $elementId = $entry->id;
                $slug      = $entry->slug;

                // Last successful sync timestamp, notes, and lock state.
                $syncRow = (new Query())
                    ->select(['synced_at', 'notes', 'locked'])
                    ->from('{{%contentiq_entry_syncs}}')
                    ->where(['element_id' => $elementId])
                    ->one();

                $syncedAt = $syncRow['synced_at'] ?? null;
                $notes    = $syncRow['notes'] ?? '';
                $locked   = (bool)($syncRow['locked'] ?? false);

                if ($syncedAt) {
                    $syncedAtFormatted = Craft::$app->getFormatter()->asDatetime($syncedAt, 'short');
                } else {
                    $syncedAtFormatted = Craft::t('contentiq-importer', 'Never');
                }

                $widgetId       = 'contentiq-sync-' . $elementId;
                $actionUrl      = UrlHelper::actionUrl('contentiq-importer/cp/widget-sync');
                $clearNotesUrl  = UrlHelper::actionUrl('contentiq-importer/cp/clear-notes');
                $toggleLockUrl  = UrlHelper::actionUrl('contentiq-importer/cp/toggle-lock');
                $csrfToken      = Craft::$app->getRequest()->getCsrfToken();

                // fieldset + legend matches Craft's native sidebar section style.
                $html  = '<fieldset>';
                $html .= '<legend class="h6">' . Html::encode('CONTENTIQ') . '</legend>';
                $html .= Html::beginTag('div', ['id' => $widgetId, 'class' => 'meta']);

                // Locked row — CSS-only lightswitch toggle.
                $lockedChecked = $locked ? ' checked' : '';
                $html .= '<style>
                  .contentiq-switch { position:relative; display:inline-block; width:34px; height:20px; }
                  .contentiq-switch input { opacity:0; width:0; height:0; }
                  .contentiq-switch .contentiq-slider { position:absolute; inset:0; background:var(--gray-300); border-radius:10px; transition:background 0.2s; cursor:pointer; }
                  .contentiq-switch .contentiq-slider::before { content:""; position:absolute; width:14px; height:14px; left:3px; bottom:3px; background:#fff; border-radius:50%; transition:transform 0.2s; }
                  .contentiq-switch input:checked + .contentiq-slider { background:var(--bg-enabled); box-shadow:inset 0 0px 0px 1px rgba(0,0,0,0.125); }
                  .contentiq-switch input:checked + .contentiq-slider::before { transform:translateX(14px); }
                  #' . $widgetId . '-btn:disabled { opacity:0.35; pointer-events:none; }
                </style>';
                $html .= '<div class="field">';
                $html .= '<div class="heading"><label for="' . $widgetId . '-lock">' . Html::encode(Craft::t('contentiq-importer', 'Locked')) . '</label></div>';
                $html .= '<div class="input ltr">';
                $html .= '<label class="contentiq-switch"><input type="checkbox" id="' . $widgetId . '-lock"' . $lockedChecked . '><span class="contentiq-slider"></span></label>';
                $html .= '</div></div>';

                // Status row — label + Sync button.
                $html .= '<div class="field">';
                $html .= '<div class="heading"><label>' . Html::encode(Craft::t('contentiq-importer', 'Status')) . '</label></div>';
                $html .= '<div class="input ltr">';
                $html .= Html::button(
                    Html::encode(Craft::t('contentiq-importer', 'Sync')),
                    [
                        'type'     => 'button',
                        'class'    => 'btn small',
                        'id'       => $widgetId . '-btn',
                        'disabled' => $locked,
                        'data'     => [
                            'element-id' => $elementId,
                            'slug'       => $slug,
                        ],
                    ],
                );
                $html .= '</div></div>';

                // Synced at row.
                $html .= '<div class="field">';
                $html .= '<div class="heading"><label>' . Html::encode(Craft::t('contentiq-importer', 'Synced at')) . '</label></div>';
                $html .= '<div class="input ltr">';
                $html .= Html::tag('span', Html::encode($syncedAtFormatted), [
                    'id'    => $widgetId . '-timestamp',
                    'class' => 'light',
                ]);
                $html .= '</div></div>';

                // Notes row.
                $html .= '<div class="field">';
                $html .= '<div class="heading" style="align-items:start;"><label>' . Html::encode(Craft::t('contentiq-importer', 'Notes')) . '</label></div>';
                $html .= '<div class="input ltr" style="flex-direction:column; align-items:flex-start; gap:0.75rem;">';
                $html .= Html::tag('div', $notes !== '' ? nl2br(Html::encode($notes)) : Html::tag('span', Html::encode('None'), ['class' => 'light']), [
                    'id'    => $widgetId . '-notes',
                    'style' => 'font-size:12px; line-height:1.5;',
                ]);
                if ($notes !== '') {
                    $html .= Html::button(
                        Html::encode(Craft::t('contentiq-importer', 'Clear')),
                        [
                            'type'  => 'button',
                            'class' => 'btn small',
                            'id'    => $widgetId . '-clear',
                        ],
                    );
                }
                $html .= '</div></div>';

                $html .= Html::endTag('div'); // .meta
                $html .= '</fieldset>';

                // Inline JS — POSTs to the CP controller action, updates the
                // timestamp on success without a page reload.
                $js = <<<JS
(function() {
    var btn   = document.getElementById('{$widgetId}-btn');
    var ts    = document.getElementById('{$widgetId}-timestamp');
    var notes = document.getElementById('{$widgetId}-notes');
    if (!btn) return;

    // Lock toggle.
    var lockEl = document.getElementById('{$widgetId}-lock');
    if (lockEl) {
        lockEl.addEventListener('change', function() {
            var isLocked = lockEl.checked;
            btn.disabled = isLocked;

            fetch('{$toggleLockUrl}', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept':        'application/json',
                    'X-CSRF-Token':  '{$csrfToken}',
                },
                body: JSON.stringify({
                    elementId: {$elementId},
                    locked: isLocked,
                }),
            });
        });
    }

    btn.addEventListener('click', function() {
        btn.textContent = 'Syncing\u2026';
        btn.disabled = true;

        fetch('{$actionUrl}', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept':        'application/json',
                'X-CSRF-Token':  '{$csrfToken}',
            },
            body: JSON.stringify({
                elementId: {$elementId},
                slug:      '{$slug}',
            }),
        })
        .then(function(r) { return r.json(); })
        .then(function(data) {
            if (data.success) {
                btn.textContent = 'Synced \u2713';
                if (ts && data.syncedAt) {
                    ts.textContent = data.syncedAt;
                    // Add reload link next to timestamp.
                    var reload = document.getElementById('{$widgetId}-reload');
                    if (!reload) {
                        reload = document.createElement('a');
                        reload.id = '{$widgetId}-reload';
                        reload.href = '#';
                        reload.className = 'go';
                        reload.style.cssText = 'margin-left:8px; font-size:12px;';
                        reload.textContent = 'Reload';
                        reload.addEventListener('click', function(e) {
                            e.preventDefault();
                            window.location.reload();
                        });
                        ts.parentNode.appendChild(reload);
                    }
                }
                if (notes) {
                    notes.innerHTML = data.notes
                        ? data.notes.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/\\n/g,'<br>')
                        : '<span class="light">None</span>';
                }
                setTimeout(function() {
                    btn.textContent = 'Sync';
                    btn.disabled = lockEl && lockEl.checked;
                }, 3000);
            } else {
                btn.textContent = 'Error';
                Craft.cp.displayError(data.error || 'Sync failed');
                setTimeout(function() {
                    btn.textContent = 'Sync';
                    btn.disabled = lockEl && lockEl.checked;
                }, 3000);
            }
        })
        .catch(function() {
            btn.textContent = 'Error';
            setTimeout(function() {
                btn.textContent = 'Sync';
                btn.disabled = lockEl && lockEl.checked;
            }, 3000);
        });
    });

    // Clear notes button.
    var clearBtn = document.getElementById('{$widgetId}-clear');
    if (clearBtn) {
        clearBtn.addEventListener('click', function() {
            fetch('{$clearNotesUrl}', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept':        'application/json',
                    'X-CSRF-Token':  '{$csrfToken}',
                },
                body: JSON.stringify({ elementId: {$elementId} }),
            })
            .then(function(r) { return r.json(); })
            .then(function(data) {
                if (data.success && notes) {
                    notes.innerHTML = '<span class="light">None</span>';
                    clearBtn.remove();
                }
            });
        });
    }
})();
JS;

                $html .= Html::tag('script', $js);

                $event->html .= $html;
            },
        );
    }
}
