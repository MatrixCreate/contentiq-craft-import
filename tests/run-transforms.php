<?php

/**
 * Zero-dependency unit runner for the pure globals transforms.
 *
 * Requires the helper class directly (no Craft bootstrap), asserts with plain
 * PHP, and exits non-zero on the first failure.
 *
 *   php tests/run-transforms.php
 *
 * @author Matrix Create <hello@matrixcreate.com>
 * @since 1.3.0
 */

require __DIR__ . '/../src/helpers/GlobalsTransforms.php';
require __DIR__ . '/../src/helpers/SharedCta.php';
require __DIR__ . '/../src/helpers/Testimonials.php';

use matrixcreate\contentiqimporter\helpers\GlobalsTransforms;

$failures = 0;
$passes   = 0;

/**
 * Asserts two values are equal (loose structural compare via var_export).
 */
function check(string $label, mixed $expected, mixed $actual): void
{
    global $failures, $passes;

    if (var_export($expected, true) === var_export($actual, true)) {
        $passes++;
        echo "  PASS  {$label}\n";
        return;
    }

    $failures++;
    echo "  FAIL  {$label}\n";
    echo "        expected: " . var_export($expected, true) . "\n";
    echo "        actual:   " . var_export($actual, true) . "\n";
}

// -----------------------------------------------------------------------------
// Opening hours — real lab shapes.
// -----------------------------------------------------------------------------
echo "Opening hours\n";

$labGroups = [
    ['days' => ['monday', 'tuesday', 'wednesday', 'thursday', 'friday'], 'closed' => false, 'opens' => '09:00', 'closes' => '17:00'],
    ['days' => ['saturday'], 'closed' => false, 'opens' => '09:00', 'closes' => '22:00'],
    ['days' => ['sunday'], 'closed' => true, 'opens' => null, 'closes' => null],
];

$expected = [
    0 => ['open' => null, 'close' => null],       // Sunday closed
    1 => ['open' => '09:00', 'close' => '17:00'],  // Monday
    2 => ['open' => '09:00', 'close' => '17:00'],  // Tuesday
    3 => ['open' => '09:00', 'close' => '17:00'],  // Wednesday
    4 => ['open' => '09:00', 'close' => '17:00'],  // Thursday
    5 => ['open' => '09:00', 'close' => '17:00'],  // Friday
    6 => ['open' => '09:00', 'close' => '22:00'],  // Saturday
];
check('mon-fri + sat groups, sunday closed', $expected, GlobalsTransforms::openingHours($labGroups));

$allBlank = [
    0 => ['open' => null, 'close' => null],
    1 => ['open' => null, 'close' => null],
    2 => ['open' => null, 'close' => null],
    3 => ['open' => null, 'close' => null],
    4 => ['open' => null, 'close' => null],
    5 => ['open' => null, 'close' => null],
    6 => ['open' => null, 'close' => null],
];
check('empty array → all blank', $allBlank, GlobalsTransforms::openingHours([]));

// A day named in no group stays blank; only the named day is set.
$oneDay = GlobalsTransforms::openingHours([
    ['days' => ['wednesday'], 'closed' => false, 'opens' => '10:00', 'closes' => '16:00'],
]);
check('unnamed days stay blank (monday)', ['open' => null, 'close' => null], $oneDay[1]);
check('named day set (wednesday)', ['open' => '10:00', 'close' => '16:00'], $oneDay[3]);

// -----------------------------------------------------------------------------
// Country lookup.
// -----------------------------------------------------------------------------
echo "Country lookup\n";

$codeToName = [
    'GB' => 'United Kingdom',
    'US' => 'United States',
    'FR' => 'France',
    'IE' => 'Ireland',
];

check('United Kingdom → GB', 'GB', GlobalsTransforms::countryCode('United Kingdom', $codeToName));
check('UK → GB', 'GB', GlobalsTransforms::countryCode('UK', $codeToName));
check('USA → US', 'US', GlobalsTransforms::countryCode('USA', $codeToName));
check('US of A → US', 'US', GlobalsTransforms::countryCode('US of A', $codeToName));
check('france (lowercase name) → FR', 'FR', GlobalsTransforms::countryCode('france', $codeToName));
check('existing ISO GB passes through', 'GB', GlobalsTransforms::countryCode('gb', $codeToName));
check('garbage → null', null, GlobalsTransforms::countryCode('Wakanda', $codeToName));
check('empty → null', null, GlobalsTransforms::countryCode('', $codeToName));
check('null → null', null, GlobalsTransforms::countryCode(null, $codeToName));

// -----------------------------------------------------------------------------
// Address split.
// -----------------------------------------------------------------------------
echo "Address split\n";

check('single line → line 1 only', [
    'addressLine1' => '1 Main Street',
    'addressLine2' => '',
    'addressLine3' => '',
], GlobalsTransforms::splitAddress('1 Main Street'));

check('two lines', [
    'addressLine1' => '10 High Street',
    'addressLine2' => 'Parker Parish',
    'addressLine3' => '',
], GlobalsTransforms::splitAddress("10 High Street\nParker Parish"));

check('three lines', [
    'addressLine1' => 'A',
    'addressLine2' => 'B',
    'addressLine3' => 'C',
], GlobalsTransforms::splitAddress("A\nB\nC"));

check('four+ lines fold into line 3', [
    'addressLine1' => 'A',
    'addressLine2' => 'B',
    'addressLine3' => 'C, D',
], GlobalsTransforms::splitAddress("A\nB\nC\nD"));

check('empty string → all blank', [
    'addressLine1' => '',
    'addressLine2' => '',
    'addressLine3' => '',
], GlobalsTransforms::splitAddress(''));

check('null → all blank', [
    'addressLine1' => '',
    'addressLine2' => '',
    'addressLine3' => '',
], GlobalsTransforms::splitAddress(null));

// -----------------------------------------------------------------------------
// URL-prefix drift.
// -----------------------------------------------------------------------------
echo "URL-prefix drift\n";

check('blog vs the-blog drifts', true, GlobalsTransforms::urlPrefixDrifts('the-blog', 'blog/{slug}'));
check('team vs meet-the-team drifts', true, GlobalsTransforms::urlPrefixDrifts('meet-the-team', 'team/{slug}'));
check('projects vs projects matches', false, GlobalsTransforms::urlPrefixDrifts('projects', 'projects/{slug}'));
check('static prefix extraction', 'blog/category', GlobalsTransforms::staticUriPrefix('blog/category/{slug}'));
check('leading token → empty prefix, no drift', false, GlobalsTransforms::urlPrefixDrifts('anything', '{slug}'));

// -----------------------------------------------------------------------------
// AssetFolderPath — the 'sitemap' assetFolderStrategy's folder-path derivation
// (src/helpers/AssetFolderPath.php, added 1.25.0).
//
// sanitizeSegment() itself calls craft\helpers\Assets::prepareAssetName(),
// which needs a booted Craft::$app (generalConfig->filenameWordSeparator) —
// unavailable in this Craft-free harness. forDocument()/withSubfolder() take
// an injectable $sanitizer callable for exactly this reason: a simple
// stand-in here exercises the real joining/fallback/collision-adjacent logic
// without touching Craft. A real Craft install's actual sanitised output
// (spaces → hyphens, etc.) is NOT what's under test below — only that the
// sanitizer is called once per segment, in order, and its output is joined/
// nested/falls-back correctly.
// -----------------------------------------------------------------------------
echo "\nAssetFolderPath — folder path derivation (1.25.0)\n";

require __DIR__ . '/../src/helpers/AssetFolderPath.php';

use matrixcreate\contentiqimporter\helpers\AssetFolderPath;

// Stand-in sanitizer: lowercase, spaces → hyphens — enough to prove segments
// are actually routed through *a* sanitizer, without depending on Craft's own.
$stubSanitizer = fn(string $s): string => strtolower(str_replace(' ', '-', trim($s)));

check(
    'nesting: three-level ancestor chain joins under the base',
    'contentiq/windows/slimline/reynaers-sl38-window',
    AssetFolderPath::forDocument(['Windows', 'Slimline', 'Reynaers SL38 Window'], 'contentiq', $stubSanitizer),
);
check(
    'nesting: homepage (single segment)',
    'contentiq/homepage',
    AssetFolderPath::forDocument(['Homepage'], 'contentiq', $stubSanitizer),
);
check(
    "base '' (volume root): no leading slash, no empty segment",
    'case-studies/telegraph-road',
    AssetFolderPath::forDocument(['Case Studies', 'Telegraph Road'], '', $stubSanitizer),
);
check(
    "base 'contentiq': prefixes every path",
    'contentiq/case-studies/telegraph-road',
    AssetFolderPath::forDocument(['Case Studies', 'Telegraph Road'], 'contentiq', $stubSanitizer),
);
check(
    'missing document.path → falls back to the flat base folder verbatim',
    'contentiq',
    AssetFolderPath::forDocument([], 'contentiq', $stubSanitizer),
);
check(
    "missing document.path with '' base → falls back to '' (volume root)",
    '',
    AssetFolderPath::forDocument([], '', $stubSanitizer),
);
check(
    'a segment that sanitizes to empty is dropped, not left as a stray slash',
    'contentiq/windows',
    AssetFolderPath::forDocument(['Windows', '   '], 'contentiq', fn(string $s) => trim($s) === '' ? '' : $stubSanitizer($s)),
);

// Folder sub-level — a ContentIQ per-page asset folder (assets[]/files[]
// item's own `folder` key) nests one level under the already-resolved page path.
check(
    'folder sub-level nests under the page path',
    'contentiq/homepage/product-category-grid',
    AssetFolderPath::withSubfolder('contentiq/homepage', 'Product Category Grid', $stubSanitizer),
);
check(
    'folder sub-level under a volume-root page path (no leading slash)',
    'homepage/hero-images',
    AssetFolderPath::withSubfolder('homepage', 'Hero Images', $stubSanitizer),
);
check(
    'null folder is a no-op — item belongs directly in the page folder',
    'contentiq/homepage',
    AssetFolderPath::withSubfolder('contentiq/homepage', null, $stubSanitizer),
);
check(
    'blank folder is a no-op',
    'contentiq/homepage',
    AssetFolderPath::withSubfolder('contentiq/homepage', '   ', $stubSanitizer),
);
check(
    'a folder name that sanitizes to empty is a no-op',
    'contentiq/homepage',
    AssetFolderPath::withSubfolder('contentiq/homepage', 'Product Grid', fn(string $s) => ''),
);

// -----------------------------------------------------------------------------
// content_types map — every row must have the keys _getContentTypesMap()
// consumers rely on, with non-empty section/entryType/contentField.
// headingField is genuinely optional (see blog_categories) so it is not
// required. This is a shape guard, not a live-Craft check — it cannot catch
// a handle that doesn't exist in a given site's schema, only a row that's
// missing a piece the importer will dereference unconditionally.
// -----------------------------------------------------------------------------
echo "\ncontent_types map shape\n";

$defaults = require __DIR__ . '/../src/config/defaults.php';
$contentTypes = $defaults['content_types'] ?? [];

check('content_types is non-empty', true, count($contentTypes) > 0);

foreach ($contentTypes as $slug => $row) {
    check("{$slug}: is array", true, is_array($row));

    if (!is_array($row)) {
        continue;
    }

    foreach (['section', 'entryType', 'contentField'] as $requiredKey) {
        check(
            "{$slug}: has non-empty '{$requiredKey}'",
            true,
            isset($row[$requiredKey]) && $row[$requiredKey] !== '',
        );
    }
}

// -----------------------------------------------------------------------------
// MatrixBuilder — collection child carrying blocks[] (§7.1/7.2).
//
// ContentIQ is about to start emitting blocks[] for collection members (case
// studies, team, blog posts) instead of one undifferentiated `content` blob.
// _importCollectionChild() now runs the same MatrixBuilder machinery the page
// path uses when blocks[] is present and non-empty. This exercises that
// machinery directly against a captured collection-child shape and asserts on
// the matrixData MatrixBuilder::build() actually returns — the real risk
// surface, given a whole-Matrix overwrite writes straight to client entries.
//
// MatrixBuilder/NodesRenderer reach Craft/Yii only by name (Craft::warning(),
// yii\base\Component, ContentIQImporter::$plugin) — none of it is exercised
// by the two block types below, so lightweight stubs (tests/fixtures/craft-
// stubs.php) are enough to run the real service classes standalone.
// -----------------------------------------------------------------------------
echo "\nMatrixBuilder — collection child blocks[] shape\n";

require __DIR__ . '/fixtures/craft-stubs.php';
// LinkHelper::hyperInertUrl() delegates scheme checking to UrlSafety, so it
// must be loaded first — this harness require-s classes by hand rather than
// autoloading (no Craft bootstrap here).
require __DIR__ . '/../src/helpers/UrlSafety.php';
require __DIR__ . '/../src/helpers/LinkHelper.php';
require __DIR__ . '/../src/helpers/CardTitle.php';
require __DIR__ . '/../src/services/CardsService.php';
require __DIR__ . '/../src/services/NodesRenderer.php';
require __DIR__ . '/../src/services/MatrixBuilder.php';

// -----------------------------------------------------------------------------
// LinkHelper::opensInNewWindow() / hyperUrlLink()
//
// opensInNewWindow() is the single source of truth for whether a ContentiQ
// button's `target` should set Hyper's `newWindow` flag — '_blank' (any case,
// untrimmed whitespace) or boolean true, everything else false. hyperUrlLink()
// must always emit the `newWindow` key so a `false` on re-sync clears a
// previously set flag (whole-page replace semantics).
// -----------------------------------------------------------------------------
echo "\nLinkHelper — opensInNewWindow() / hyperUrlLink()\n";

use matrixcreate\contentiqimporter\helpers\LinkHelper;

check('opensInNewWindow(): "_blank" is true', true, LinkHelper::opensInNewWindow('_blank'));
check('opensInNewWindow(): " _BLANK " (mixed case, padded) is true', true, LinkHelper::opensInNewWindow(' _BLANK '));
check('opensInNewWindow(): boolean true is true', true, LinkHelper::opensInNewWindow(true));
check('opensInNewWindow(): null is false', false, LinkHelper::opensInNewWindow(null));
check('opensInNewWindow(): empty string is false', false, LinkHelper::opensInNewWindow(''));
check('opensInNewWindow(): "_self" is false', false, LinkHelper::opensInNewWindow('_self'));
check('opensInNewWindow(): boolean false is false', false, LinkHelper::opensInNewWindow(false));

check(
    'hyperUrlLink(): target=_blank sets newWindow true, other keys unchanged',
    [
        'type'      => 'verbb\\hyper\\links\\Url',
        'handle'    => 'default-verbb-hyper-links-url',
        'linkValue' => 'https://example.com',
        'linkText'  => 'Read more',
        'linkClass' => 'btn btn-primary',
        'newWindow' => true,
    ],
    LinkHelper::hyperUrlLink('Read more', 'https://example.com', '_blank'),
);
check(
    'hyperUrlLink(): no target always emits newWindow false',
    false,
    LinkHelper::hyperUrlLink('Read more', 'https://example.com')['newWindow'] ?? null,
);

$fakeImages = new class {
    public function claimFailureReport(array $file): bool { return true; }
    public function forgetFailureReports(): void {}
    public function importFromField($value, $dryRun)
    {
        return null;
    }
};

$fakeImports = new class {
    public function getContentTypesMap(): array
    {
        return [];
    }
};

$fakePlugin = new class {
    public $nodes;
    public $images;
    public $imports;
};
$fakePlugin->nodes   = new \matrixcreate\contentiqimporter\services\NodesRenderer();
$fakePlugin->images  = $fakeImages;
$fakePlugin->imports = $fakeImports;

\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = $fakePlugin;

$fixture = json_decode(
    file_get_contents(__DIR__ . '/fixtures/collection-child-with-blocks.json'),
    true,
);

$matrixBuilder = new \matrixcreate\contentiqimporter\services\MatrixBuilder();
$matrixBuilder->prepare(['blockOverrides' => []]);

$built = $matrixBuilder->build($fixture['blocks'], false, $fixture['document']['slug']);

check('matrixData has one outer entry per block', 2, count($built['matrixData']));
check('new1 (usp) outer type', 'contentiqUsp', $built['matrixData']['new1']['type'] ?? null);
check(
    'new1 (usp) richText renders heading + list',
    '<h2>Why it matters</h2><ul><li>Reduces bycatch</li><li>Protects reef habitats</li><li>Supports local fisheries</li></ul>',
    $built['matrixData']['new1']['fields']['richText'] ?? null,
);
check('new2 (text) outer type', 'text', $built['matrixData']['new2']['type'] ?? null);
check('new2 (text) columnLayout passes through', 'singleColumn', $built['matrixData']['new2']['fields']['columnLayout'] ?? null);

$textBlocks = $built['matrixData']['new2']['fields']['textBlocks'] ?? [];
check('new2 (text) has one inner textBlock', 1, count($textBlocks));
check('new2 (text) inner entry type', 'textBlock', $textBlocks['new1']['type'] ?? null);
check(
    'new2 (text) inner richText renders the paragraph',
    '<p>Our approach combines survey data with on-the-ground partnerships.</p>',
    $textBlocks['new1']['fields']['richText'] ?? null,
);

check('blockReport has one row per block, none skipped', [false, false], array_column($built['blockReport'], 'skipped'));

// -----------------------------------------------------------------------------
// MatrixBuilder — text block column routing.
//
// The Craft Starter's `text` entry type now carries the first column's Rich
// Text itself; `textBlocks` holds at most one further column. Older forks have
// no such field on the outer entry type, and writing to it there would lose the
// column without a trace (Craft's Matrix save path catches
// InvalidFieldException and moves on), so MatrixBuilder probes the layout and
// falls back to the pre-split shape. Both shapes are asserted here through the
// entryTypeFieldProbe seam — the standalone runner has no Craft app to ask.
// -----------------------------------------------------------------------------
echo "\nMatrixBuilder — text block column routing\n";

/**
 * Builds one `text` block against a given layout shape.
 */
$buildTextBlock = static function(array $fields, bool $outerHasRichText): array {
    $builder = new \matrixcreate\contentiqimporter\services\MatrixBuilder();
    $builder->prepare(['blockOverrides' => []]);
    $builder->entryTypeFieldProbe = static fn(string $entryType, string $handle): bool => $outerHasRichText
        && $entryType === 'text'
        && $handle === 'richText';

    return $builder->build([['type' => 'text', 'fields' => $fields]]);
};

$heading = ['type' => 'heading', 'level' => 2, 'text' => 'Our Approach'];
$para1   = ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'First column body.']]];
$para2   = ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Second column body.']]];

// Single column, current layout — everything lands on the outer entry.
$single = $buildTextBlock(['columns' => 'singleColumn', 'nodes' => [$heading, $para1]], true);

check(
    'singleColumn: outer richText holds the whole column',
    '<h2>Our Approach</h2><p>First column body.</p>',
    $single['matrixData']['new1']['fields']['richText'] ?? null,
);
check(
    'singleColumn: textBlocks emitted empty (clears stale inner blocks)',
    [],
    $single['matrixData']['new1']['fields']['textBlocks'] ?? null,
);
check('singleColumn: no layout warning', [], $single['warnings']);

// Two columns, current layout — split at the first heading, second half nested.
$two = $buildTextBlock(['columns' => 'twoColumns', 'nodes' => [$heading, $para1, $para2]], true);

check(
    'twoColumns: outer richText holds the first column',
    '<h2>Our Approach</h2>',
    $two['matrixData']['new1']['fields']['richText'] ?? null,
);
check(
    'twoColumns: one inner block holds the second column',
    ['new1'],
    array_keys($two['matrixData']['new1']['fields']['textBlocks'] ?? []),
);
check(
    'twoColumns: inner richText holds everything after the heading',
    '<p>First column body.</p><p>Second column body.</p>',
    $two['matrixData']['new1']['fields']['textBlocks']['new1']['fields']['richText'] ?? null,
);

// Two columns, pre-split layout — both columns stay in the inner Matrix.
$legacy = $buildTextBlock(['columns' => 'twoColumns', 'nodes' => [$heading, $para1, $para2]], false);

check(
    'legacy layout: nothing written to the outer richText',
    null,
    $legacy['matrixData']['new1']['fields']['richText'] ?? null,
);
check(
    'legacy layout: both columns stay as inner blocks',
    ['new1', 'new2'],
    array_keys($legacy['matrixData']['new1']['fields']['textBlocks'] ?? []),
);
check(
    'legacy layout: first inner block is the heading column',
    '<h2>Our Approach</h2>',
    $legacy['matrixData']['new1']['fields']['textBlocks']['new1']['fields']['richText'] ?? null,
);
check('legacy layout: warns once about the pre-split layout', 1, count($legacy['warnings']));
check(
    'legacy layout: warning names the entry type and field',
    true,
    isset($legacy['warnings'][0])
        && str_contains($legacy['warnings'][0], "'text'")
        && str_contains($legacy['warnings'][0], "'richText'"),
);

// -----------------------------------------------------------------------------
// NodesRenderer::renderSegmented() — Text block nested action buttons.
//
// The one path that does NOT inline a ctaButton node as an <a> — it splits
// nodes into an ordered {html}/{buttons} segment list so MatrixBuilder's Text
// block handling can lift button runs into CKEditor nested `actionButtons`
// entries (textBlockNestedButtons — see docs/block-mapping.md). render() and
// _renderCtaButton() are unchanged; this is a wholly separate output shape.
// -----------------------------------------------------------------------------
echo "\nNodesRenderer — renderSegmented()\n";

$segRenderer = new \matrixcreate\contentiqimporter\services\NodesRenderer();

$introPara  = ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Intro copy.']]];
$closePara  = ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Closing copy.']]];
$learnBtn   = ['type' => 'ctaButton', 'label' => 'Learn more', 'url' => '/learn', 'target' => null];
$buyBtn     = ['type' => 'ctaButton', 'label' => 'Buy now', 'url' => '/buy', 'target' => '_blank'];
$emptyBtn   = ['type' => 'ctaButton', 'label' => '', 'url' => ''];

check(
    'renderSegmented(): prose only — one html segment',
    [['html' => '<p>Intro copy.</p>']],
    $segRenderer->renderSegmented([$introPara]),
);

$proseButtonsProse = $segRenderer->renderSegmented([$introPara, $learnBtn, $buyBtn, $closePara]);
check('renderSegmented(): prose, 2 consecutive buttons, prose — 3 segments', 3, count($proseButtonsProse));
check('renderSegmented(): first segment is the leading prose', ['html' => '<p>Intro copy.</p>'], $proseButtonsProse[0] ?? null);
check(
    'renderSegmented(): middle segment holds both buttons in order',
    ['buttons' => [
        ['label' => 'Learn more', 'url' => '/learn', 'target' => null],
        ['label' => 'Buy now', 'url' => '/buy', 'target' => '_blank'],
    ]],
    $proseButtonsProse[1] ?? null,
);
check('renderSegmented(): last segment is the trailing prose', ['html' => '<p>Closing copy.</p>'], $proseButtonsProse[2] ?? null);

$startAndEnd = $segRenderer->renderSegmented([$learnBtn, $introPara, $buyBtn]);
check(
    'renderSegmented(): buttons at start and end — separate segments',
    [
        ['buttons' => [['label' => 'Learn more', 'url' => '/learn', 'target' => null]]],
        ['html' => '<p>Intro copy.</p>'],
        ['buttons' => [['label' => 'Buy now', 'url' => '/buy', 'target' => '_blank']]],
    ],
    $startAndEnd,
);

check(
    'renderSegmented(): a button with empty label AND url is skipped (no split, no empty segment)',
    [['html' => '<p>Intro copy.</p><p>Closing copy.</p>']],
    $segRenderer->renderSegmented([$introPara, $emptyBtn, $closePara]),
);

check(
    'renderSegmented(): html segment output identical to render() for the same nodes',
    $segRenderer->render([$introPara, $closePara]),
    $segRenderer->renderSegmented([$introPara, $closePara])[0]['html'] ?? null,
);

// -----------------------------------------------------------------------------
// MatrixBuilder — Text block nested action buttons (textBlockNestedButtons).
//
// Enabled by default (defaults.php) — a 'text' block's ctaButton nodes must
// be lifted out of richText (no inline <a class="btn...) and queued in the
// pendingNestedButtons side channel for ImportService::_writeNestedActionButtons()
// to turn into CKEditor nested entries once the owner entry is saved.
// -----------------------------------------------------------------------------
echo "\nMatrixBuilder — Text block nested action buttons\n";

$nestedButtonsBuilder = new \matrixcreate\contentiqimporter\services\MatrixBuilder();
$nestedButtonsBuilder->prepare(['blockOverrides' => []]);
$nestedButtonsBuilder->entryTypeFieldProbe = static fn(string $entryType, string $handle): bool => $entryType === 'text' && $handle === 'richText';

$nestedButtonsBuilt = $nestedButtonsBuilder->build([[
    'type'   => 'text',
    'id'     => 'block-nested-buttons',
    'fields' => [
        'columns' => 'singleColumn',
        'nodes'   => [$introPara, $learnBtn, $closePara],
    ],
]]);

check(
    'textBlockNestedButtons: richText carries no inline <a class="btn...',
    false,
    str_contains($nestedButtonsBuilt['matrixData']['new1']['fields']['richText'] ?? '', '<a class="btn'),
);
check(
    'textBlockNestedButtons: richText is the prose only (button run dropped)',
    '<p>Intro copy.</p><p>Closing copy.</p>',
    $nestedButtonsBuilt['matrixData']['new1']['fields']['richText'] ?? null,
);
check(
    'textBlockNestedButtons: pendingNestedButtons populated for the block key',
    true,
    isset($nestedButtonsBuilt['pendingNestedButtons']['new1']['richText']),
);
check(
    'textBlockNestedButtons: pending segment list holds the button run',
    [['label' => 'Learn more', 'url' => '/learn', 'target' => null]],
    $nestedButtonsBuilt['pendingNestedButtons']['new1']['richText'][1]['buttons'] ?? null,
);

// -----------------------------------------------------------------------------
// MatrixBuilder — cards block, detected mode, button → cardLink.
//
// The `card` entry type has no `actionButtonLabel` field — only `cardLink`
// (verbb Hyper) and `showActionButton` (Lightswitch). A detected card's
// {label, url} button must write a Hyper Url link array to `cardLink` and
// flip `showActionButton` on; a card with no button must emit an empty
// `cardLink` array and leave `showActionButton` off (never an omitted key —
// see AGENTS.md's "phantom blocks" rule).
// -----------------------------------------------------------------------------
echo "\nMatrixBuilder — cards block detected mode button → cardLink\n";

$cardsBuilder = new \matrixcreate\contentiqimporter\services\MatrixBuilder();
$cardsBuilder->prepare(['blockOverrides' => []]);

$cardsBuilt = $cardsBuilder->build([
    [
        'type'   => 'cards',
        'fields' => [
            'mode'  => 'detected',
            'cards' => [
                [
                    'heading' => ['level' => 3, 'text' => 'With a button'],
                    'button'  => ['label' => 'Read more', 'url' => '/about/team', 'target' => null],
                ],
                [
                    'heading' => ['level' => 3, 'text' => 'No button'],
                    'button'  => ['label' => '', 'url' => null],
                ],
                [
                    'heading' => ['level' => 3, 'text' => 'New-tab button'],
                    'button'  => ['label' => 'Read more', 'url' => '/about/team', 'target' => '_blank'],
                ],
            ],
        ],
    ],
]);

$cardEntries = $cardsBuilt['matrixData']['new1']['fields']['entryCards'] ?? [];

check(
    'card with a button: cardLink holds one Hyper Url link',
    [[
        'type'      => 'verbb\\hyper\\links\\Url',
        'handle'    => 'default-verbb-hyper-links-url',
        'linkValue' => '/about/team',
        'linkText'  => 'Read more',
        'linkClass' => 'btn btn-primary',
        'newWindow' => false,
    ]],
    $cardEntries['new1']['fields']['cardLink'] ?? null,
);
check(
    'card with a button: showActionButton is true',
    true,
    $cardEntries['new1']['fields']['showActionButton'] ?? null,
);
check(
    'card without a button: cardLink is empty',
    [],
    $cardEntries['new2']['fields']['cardLink'] ?? null,
);
check(
    'card without a button: showActionButton is false',
    false,
    $cardEntries['new2']['fields']['showActionButton'] ?? null,
);
check(
    'card with target=_blank button: cardLink newWindow is true',
    true,
    $cardEntries['new3']['fields']['cardLink'][0]['newWindow'] ?? null,
);

// -----------------------------------------------------------------------------
// Standalone cards (1.38.0) — detected-mode cards become Cards-section entries.
//
// The stub harness has no element saves or DB, so CardsService is replaced by a
// recording double; what is asserted is everything MatrixBuilder owns: spec
// extraction (title derivation, link array, empty button → [], body HTML), the
// outer-block fields, the layout probes + warnings, the legacy fallback, the
// identity key handed to the service, and pruning calls. CardsService's own
// create/update/delete behaviour needs a live Craft install.
// -----------------------------------------------------------------------------
echo "\nCardTitle — plain-text native title\n";

use matrixcreate\contentiqimporter\helpers\CardTitle;

check('title: plain heading', 'Rooms', CardTitle::derive(['level' => 3, 'text' => 'Rooms'], 1));
check('title: tags stripped, entities decoded, whitespace collapsed', 'Bed & Breakfast now', CardTitle::derive(['text' => "<em>Bed &amp;\n Breakfast</em>   now"], 1));
check('title: nbsp entity collapses to one space', 'A B', CardTitle::derive(['text' => 'A&nbsp;&nbsp;B'], 1));
check('title: string heading accepted', 'Spa', CardTitle::derive('Spa', 1));
check('title: missing heading falls back to Card N (1-based)', 'Card 3', CardTitle::derive(null, 3));
check('title: whitespace-only falls back', 'Card 2', CardTitle::derive(['text' => " \n "], 2));
check('title: tag-only falls back', 'Card 1', CardTitle::derive(['text' => '<br>'], 1));
check('title: capped at 255 characters', 255, mb_strlen(CardTitle::derive(['text' => str_repeat('é', 400)], 1)));

echo "\nMatrixBuilder — standalone cards\n";

$cardsDouble = new class {
    public bool $available = true;
    public array $syncCalls = [];
    public array $pruneBlockCalls = [];
    public array $pruneStaleCalls = [];
    public array $syncResult = ['ids' => [101, 102, 103], 'created' => 3, 'updated' => 0, 'deleted' => 0, 'warnings' => []];

    public function isAvailable(string $section, string $entryType): bool
    {
        return $this->available;
    }

    public function sync(int $pageId, string $blockId, array $specs, array $cfg, bool $dryRun): array
    {
        $this->syncCalls[] = compact('pageId', 'blockId', 'specs', 'cfg', 'dryRun');

        return $this->syncResult;
    }

    public function pruneBlock(int $pageId, string $blockId, int $keep, array $cfg, bool $dryRun): array
    {
        $this->pruneBlockCalls[] = [$pageId, $blockId, $keep, $dryRun];

        return ['deleted' => 2, 'warnings' => []];
    }

    public function pruneStale(int $pageId, array $present, array $cfg, bool $dryRun): array
    {
        $this->pruneStaleCalls[] = [$pageId, $present, $dryRun];

        return ['deleted' => 0, 'warnings' => []];
    }
};

$cardsPlugin = new class {
    public $nodes;
    public $images;
    public $imports;
    public $cards;
};
$cardsPlugin->nodes   = $fakePlugin->nodes;
$cardsPlugin->images  = $fakeImages;
$cardsPlugin->imports = $fakeImports;
$cardsPlugin->cards   = $cardsDouble;
$previousCardsPlugin  = \matrixcreate\contentiqimporter\ContentIQImporter::$plugin;
\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = $cardsPlugin;

$standaloneBuilder = static function (array $layoutFields = ['entries', 'richText', 'cardsInThisBlock', 'useChildPages', 'entryCards']): \matrixcreate\contentiqimporter\services\MatrixBuilder {
    $b = new \matrixcreate\contentiqimporter\services\MatrixBuilder();
    $b->prepare(['blockOverrides' => []]);
    $b->entryTypeFieldProbe = static fn(string $type, string $handle): bool => $type === 'entryCards' && in_array($handle, $layoutFields, true);

    return $b;
};

$detectedCardsBlock = [
    'type'   => 'cards',
    'id'     => 'Cards-0',
    'fields' => [
        'mode'  => 'detected',
        'intro' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Intro.']]]],
        'cards' => [
            [
                'heading' => ['level' => 3, 'text' => 'With a button'],
                'body'    => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Body one.']]]],
                'button'  => ['label' => 'Read more', 'url' => '/about', 'target' => '_blank'],
            ],
            [
                'body'   => [],
                'button' => ['label' => '', 'url' => null],
            ],
            [
                'heading' => ['level' => 3, 'text' => '<b>Third</b> &amp; last'],
            ],
        ],
    ],
];

$sb    = $standaloneBuilder();
$built = $sb->build([$detectedCardsBlock], false, 'home', [], '', 42);
$call  = $cardsDouble->syncCalls[0] ?? [];
$specs = $call['specs'] ?? [];
$outer = $built['matrixData']['new1']['fields'] ?? [];

check('standalone: sync keyed by (page id, block id)', [42, 'Cards-0', false], [$call['pageId'] ?? null, $call['blockId'] ?? null, $call['dryRun'] ?? null]);
check('standalone: section/entryType config handed to the service', ['cards', 'standaloneCard'], [$call['cfg']['section'] ?? null, $call['cfg']['entryType'] ?? null]);
check('standalone: one spec per card', 3, count($specs));
check('standalone: title from heading', 'With a button', $specs[0]['title'] ?? null);
check('standalone: missing heading → Card 2', 'Card 2', $specs[1]['title'] ?? null);
check('standalone: title tags stripped + entities decoded', 'Third & last', $specs[2]['title'] ?? null);
check('standalone: body is NodesRenderer HTML', '<p>Body one.</p>', $specs[0]['fields']['cardText'] ?? null);
check(
    'standalone: button → Hyper Url link, newWindow from target',
    [[
        'type'      => 'verbb\\hyper\\links\\Url',
        'handle'    => 'default-verbb-hyper-links-url',
        'linkValue' => '/about',
        'linkText'  => 'Read more',
        'linkClass' => 'btn btn-primary',
        'newWindow' => true,
    ]],
    $specs[0]['fields']['cardLink'] ?? null,
);
check('standalone: empty label AND url → []', [], $specs[1]['fields']['cardLink'] ?? null);
check('standalone: absent button → []', [], $specs[2]['fields']['cardLink'] ?? null);
check('standalone: no showActionButton key on any spec', [false, false, false], array_map(static fn(array $sp): bool => array_key_exists('showActionButton', $sp['fields']), $specs));
check('standalone: no image → empty cardImage', [], $specs[0]['fields']['cardImage'] ?? null);
check('standalone: entries holds the synced ids', [101, 102, 103], $outer['entries'] ?? null);
check('standalone: cardsInThisBlock automatic + useChildPages false', ['automatic', false], [$outer['cardsInThisBlock'] ?? null, $outer['useChildPages'] ?? null]);
check('standalone: intro still on richText', '<p>Intro.</p>', $outer['richText'] ?? null);
check('standalone: legacy entryCards cleared with an empty array', [], $outer['entryCards'] ?? 'MISSING');
check('standalone: no warnings when everything is present', [], $built['warnings']);
check('standalone: stale-prune called with this payload\'s cards block ids', [[42, ['Cards-0'], false]], $cardsDouble->pruneStaleCalls);

// Multi-button cards (export schema 1.6.0, importer 1.41.0).
echo "\nMatrixBuilder — standalone cards, multiple buttons\n";
$btn = static fn(string $l, string $u, ?string $t = null): array => ['label' => $l, 'url' => $u, 'target' => $t];
$para = [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Body.']]]];
$multiBlock = [
    'type' => 'cards', 'id' => 'Cards-M',
    'fields' => ['mode' => 'detected', 'intro' => [], 'cards' => [
        ['heading' => ['level' => 3, 'text' => 'Three'], 'body' => $para, 'button' => $btn('One', '/one'), 'buttons' => [$btn('One', '/one'), $btn('Two', '/two', '_blank'), $btn('Three', '/three')]],
        ['heading' => ['level' => 3, 'text' => 'One'], 'body' => $para, 'button' => $btn('Solo', '/solo'), 'buttons' => [$btn('Solo', '/solo')]],
        ['heading' => ['level' => 3, 'text' => 'None'], 'body' => $para, 'button' => null, 'buttons' => []],
        ['heading' => ['level' => 3, 'text' => 'Legacy 1.5.0'], 'body' => $para, 'button' => $btn('Old', '/old')],
    ]],
];
$multiBuilder = static function (bool $cardHasActionButtons) use ($cardsDouble): \matrixcreate\contentiqimporter\services\MatrixBuilder {
    $b = new \matrixcreate\contentiqimporter\services\MatrixBuilder();
    $b->prepare(['blockOverrides' => []]);
    $b->entryTypeFieldProbe = static fn(string $type, string $handle): bool =>
        ($type === 'entryCards' && in_array($handle, ['entries', 'richText', 'cardsInThisBlock', 'useChildPages', 'entryCards'], true))
        || ($cardHasActionButtons && $type === 'standaloneCard' && $handle === 'actionButtons');

    return $b;
};

$cardsDouble->syncCalls = [];
$built = $multiBuilder(true)->build([$multiBlock], false, 'home', [], '', 42);
$mSpecs = $cardsDouble->syncCalls[0]['specs'] ?? [];
$ab = $mSpecs[0]['fields']['actionButtons'] ?? null;
check('multi: 3-button card cardLink is the FIRST button', ['One', '/one'], [$mSpecs[0]['fields']['cardLink'][0]['linkText'] ?? null, $mSpecs[0]['fields']['cardLink'][0]['linkValue'] ?? null]);
check('multi: 3-button card writes 3 actionButtons in order', ['new1', 'new2', 'new3'], is_array($ab) ? array_keys($ab) : $ab);
check('multi: actionButtons entries are actionButton type', ['actionButton', 'actionButton', 'actionButton'], array_column($ab ?? [], 'type'));
check('multi: actionButtons labels in source order', ['One', 'Two', 'Three'], array_map(static fn(array $r): ?string => $r['fields']['actionButton'][0]['linkText'] ?? null, array_values($ab ?? [])));
check('multi: second button keeps target', true, $ab['new2']['fields']['actionButton'][0]['newWindow'] ?? null);
check('multi: 1-button card sets cardLink, actionButtons []', ['Solo', []], [$mSpecs[1]['fields']['cardLink'][0]['linkText'] ?? null, $mSpecs[1]['fields']['actionButtons'] ?? 'MISSING']);
check('multi: 0-button card has empty cardLink and actionButtons []', [[], []], [$mSpecs[2]['fields']['cardLink'] ?? 'MISSING', $mSpecs[2]['fields']['actionButtons'] ?? 'MISSING']);
check('multi: 1.5.0 card (only button) keeps cardLink, actionButtons []', ['Old', []], [$mSpecs[3]['fields']['cardLink'][0]['linkText'] ?? null, $mSpecs[3]['fields']['actionButtons'] ?? 'MISSING']);
check('multi: no warnings when the layout has actionButtons', [], $built['warnings']);

$cardsDouble->syncCalls = [];
$built = $multiBuilder(false)->build([$multiBlock], false, 'home', [], '', 42);
$mSpecs = $cardsDouble->syncCalls[0]['specs'] ?? [];
check('multi: layout without actionButtons — first-only via cardLink', 'One', $mSpecs[0]['fields']['cardLink'][0]['linkText'] ?? null);
check('multi: layout without actionButtons — no actionButtons key written', [false, false, false, false], array_map(static fn(array $sp): bool => array_key_exists('actionButtons', $sp['fields']), $mSpecs));
check('multi: layout without actionButtons — exactly one warning', 1, count(array_filter($built['warnings'], static fn(string $w): bool => str_contains($w, "no 'actionButtons' field"))));

// cardTitle mirrors the entry title when (and only when) the card layout has it.
$ctBuilder = static function (bool $has): \matrixcreate\contentiqimporter\services\MatrixBuilder {
    $b = new \matrixcreate\contentiqimporter\services\MatrixBuilder();
    $b->prepare(['blockOverrides' => []]);
    $b->entryTypeFieldProbe = static fn(string $type, string $handle): bool =>
        ($type === 'entryCards' && in_array($handle, ['entries', 'richText', 'cardsInThisBlock', 'useChildPages', 'entryCards'], true))
        || ($has && $type === 'standaloneCard' && $handle === 'cardTitle');

    return $b;
};
$cardsDouble->syncCalls = [];
$built = $ctBuilder(true)->build([$detectedCardsBlock], false, 'home', [], '', 42);
$ctSpecs = $cardsDouble->syncCalls[0]['specs'] ?? [];
check('cardTitle: written = plain-text heading (same as entry title)', ['With a button', 'Card 2', 'Third & last'], array_map(static fn(array $sp): mixed => $sp['fields']['cardTitle'] ?? null, $ctSpecs));
check('cardTitle: always equals the spec title', true, $ctSpecs[0]['title'] === $ctSpecs[0]['fields']['cardTitle'] && $ctSpecs[2]['title'] === $ctSpecs[2]['fields']['cardTitle']);
$cardsDouble->syncCalls = [];
$built = $ctBuilder(false)->build([$detectedCardsBlock], false, 'home', [], '', 42);
$ctSpecs = $cardsDouble->syncCalls[0]['specs'] ?? [];
check('cardTitle: layout without it -> not written, no warning', [[false, false, false], []], [array_map(static fn(array $sp): bool => array_key_exists('cardTitle', $sp['fields']), $ctSpecs), $built['warnings']]);

// Children-fallback parser collects every button (specs path, standaloneCard has actionButtons).
$fbNodes = [
    ['type' => 'heading', 'level' => 3, 'text' => 'A'],
    ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'a']]],
    ['type' => 'ctaButton', 'label' => 'A1', 'url' => '/a1'],
    ['type' => 'ctaButton', 'label' => 'A2', 'url' => '/a2', 'target' => '_blank'],
    ['type' => 'heading', 'level' => 3, 'text' => 'B'],
    ['type' => 'ctaButton', 'label' => 'B1', 'url' => '/b1'],
];
$fb = $multiBuilder(true)->buildChildrenFallbackCardSpecs($fbNodes);
check('children fallback: cardLink = first button (was last)', 'A1', $fb['specs'][0]['fields']['cardLink'][0]['linkText'] ?? null);
check('children fallback: 2 buttons collected in order', ['A1', 'A2'], array_map(static fn(array $r): ?string => $r['fields']['actionButton'][0]['linkText'] ?? null, array_values($fb['specs'][0]['fields']['actionButtons'] ?? [])));
check('children fallback: single-button item keeps actionButtons []', [], $fb['specs'][1]['fields']['actionButtons'] ?? 'MISSING');

// Layout probes — fields missing from entryCards are warned about, not written.
$cardsDouble->syncCalls = [];
$sb    = $standaloneBuilder(['entries']);
$built = $sb->build([$detectedCardsBlock], false, 'home', [], '', 42);
$outer = $built['matrixData']['new1']['fields'] ?? [];
check('probe: missing cardsInThisBlock/useChildPages are not written', [false, false], [array_key_exists('cardsInThisBlock', $outer), array_key_exists('useChildPages', $outer)]);
check('probe: entries still written', [101, 102, 103], $outer['entries'] ?? null);
check('probe: missing richText drops the intro with a warning', [false, 1], [
    array_key_exists('richText', $outer),
    count(array_filter($built['warnings'], static fn(string $w): bool => str_contains($w, "no 'richText' field"))),
]);
check('probe: missing legacy entryCards field → no empty-array write', false, array_key_exists('entryCards', $outer));
check('probe: absent mode fields are the normal upgraded state — no warning', 0, count(array_filter($built['warnings'], static fn(string $w): bool => str_contains($w, 'cardsInThisBlock') || str_contains($w, 'useChildPages'))));

// No `entries` field → standalone is unusable: legacy nested cards + warning.
$cardsDouble->syncCalls = [];
$sb    = $standaloneBuilder(['richText', 'entryCards', 'cardsInThisBlock', 'useChildPages']);
$built = $sb->build([$detectedCardsBlock], false, 'home', [], '', 42);
check('no entries field: nothing synced', 0, count($cardsDouble->syncCalls));
check('no entries field: legacy manual cards written', 'manual', $built['matrixData']['new1']['fields']['cardsInThisBlock'] ?? null);
check('no entries field: warned', 1, count(array_filter($built['warnings'], static fn(string $w): bool => str_contains($w, "no 'entries' field"))));

// Missing Cards section / entry type → legacy path unchanged, warned once per run.
$cardsDouble->syncCalls = [];
$cardsDouble->pruneBlockCalls = [];
$cardsDouble->pruneStaleCalls = [];
$cardsDouble->available = false;
$sb     = $standaloneBuilder();
$built  = $sb->build([$detectedCardsBlock], false, 'home', [], '', 42);
$built2 = $sb->build([$detectedCardsBlock], false, 'home', [], '', 43);
$legacyEntries = $built['matrixData']['new1']['fields']['entryCards'] ?? [];
check('fallback: nothing synced', 0, count($cardsDouble->syncCalls));
check('fallback: nested manual cards as before', ['manual', 3], [$built['matrixData']['new1']['fields']['cardsInThisBlock'] ?? null, count($legacyEntries)]);
check('fallback: legacy cards keep showActionButton', true, $legacyEntries['new1']['fields']['showActionButton'] ?? null);
check('fallback: warns that the section was not found', 1, count(array_filter($built['warnings'], static fn(string $w): bool => str_contains($w, "Cards section 'cards' / entry type 'standaloneCard' not found — falling back to nested manual cards"))));
check('fallback: warning is raised once per run, not per page', 0, count(array_filter($built2['warnings'], static fn(string $w): bool => str_contains($w, 'falling back'))));
check('fallback: no pruning when standalone is inactive', [[], []], [$cardsDouble->pruneBlockCalls, $cardsDouble->pruneStaleCalls]);
$cardsDouble->available = true;

// No page id → legacy path (no identity to key on).
$cardsDouble->syncCalls = [];
$built = $standaloneBuilder()->build([$detectedCardsBlock], false, 'home');
check('no page id: legacy nested cards, nothing synced', ['manual', 0], [$built['matrixData']['new1']['fields']['cardsInThisBlock'] ?? null, count($cardsDouble->syncCalls)]);

// Block without a payload id → synthetic cards-N identity.
$cardsDouble->syncCalls = [];
$noIdBlock = $detectedCardsBlock;
unset($noIdBlock['id']);
$standaloneBuilder()->build([$noIdBlock, $noIdBlock], false, 'home', [], '', 42);
check('synthetic block ids: cards-1, cards-2', ['cards-1', 'cards-2'], array_map(static fn(array $c): string => $c['blockId'], $cardsDouble->syncCalls));

// Dry run: passed through, planned counts reported, nothing relies on writes.
$cardsDouble->syncCalls   = [];
$cardsDouble->syncResult  = ['ids' => [], 'created' => 3, 'updated' => 0, 'deleted' => 1, 'warnings' => []];
$built = $standaloneBuilder()->build([$detectedCardsBlock], true, 'home', [], '', 42);
check('dry run: service told dryRun=true', true, $cardsDouble->syncCalls[0]['dryRun'] ?? null);
check('dry run: planned counts reported', 1, count(array_filter($built['warnings'], static fn(string $w): bool => str_contains($w, 'would create 3, update 0 and delete 1'))));
$cardsDouble->syncResult = ['ids' => [101, 102, 103], 'created' => 3, 'updated' => 0, 'deleted' => 0, 'warnings' => []];

// pages / children modes own no standalone cards: block pruned in pass 1 (host-parent) or deferred (parent set).
$cardsDouble->pruneBlockCalls = [];
$built = $standaloneBuilder()->build([[
    'type' => 'cards', 'id' => 'Cards-1',
    'fields' => ['mode' => 'pages', 'cards' => [['page' => ['slug' => 'rooms', 'id' => 7]]]],
]], false, 'home', [], '', 42);
check('pages mode: block pruned to zero cards', [[42, 'Cards-1', 0, false]], $cardsDouble->pruneBlockCalls);
check('pages mode: ref set carries pageId + blockId for pass 2', [42, 'Cards-1'], [$built['cardRefs'][0]['pageId'] ?? null, $built['cardRefs'][0]['blockId'] ?? null]);

$cardsDouble->pruneBlockCalls = [];
$built = $standaloneBuilder()->build([[
    'type' => 'cards', 'id' => 'Cards-2',
    'fields' => ['mode' => 'children', 'parent' => ['slug' => 'elsewhere', 'id' => 9], 'intro' => []],
]], false, 'home', [], '', 42);
check('children mode, deferred parent: pruning left to pass 2', [], $cardsDouble->pruneBlockCalls);
check('children mode, deferred parent: ref set carries identity', [42, 'Cards-2'], [$built['cardRefs'][0]['pageId'] ?? null, $built['cardRefs'][0]['blockId'] ?? null]);

// Mode fields absent from the project (upgraded state): never emitted, never warned.
$noModeFields = static fn(array $block, array $layout = ['entries', 'richText']): array => $standaloneBuilder($layout)->build([$block], false, 'home', [], '', 42);
$pagesBlock    = ['type' => 'cards', 'id' => 'Cards-5', 'fields' => ['mode' => 'pages', 'cards' => [['page' => ['slug' => 'rooms', 'id' => 7]]]]];
$hostBlock     = ['type' => 'cards', 'id' => 'Cards-6', 'fields' => ['mode' => 'children', 'parent' => ['slug' => 'home', 'id' => 1]]];
$parentBlock   = ['type' => 'cards', 'id' => 'Cards-7', 'fields' => ['mode' => 'children', 'parent' => ['slug' => 'elsewhere', 'id' => 9]]];
foreach (['pages' => $pagesBlock, 'children host' => $hostBlock, 'children parent' => $parentBlock] as $label => $blk) {
    $r = $noModeFields($blk);
    $f = $r['matrixData']['new1']['fields'];
    check("absent mode fields, {$label}: no cardsInThisBlock/useChildPages keys, no warnings", [false, false, []], [
        array_key_exists('cardsInThisBlock', $f), array_key_exists('useChildPages', $f), $r['warnings'],
    ]);
    check("absent mode fields, {$label}: not in the report", [], array_values(array_intersect($r['blockReport'][0]['fields'], ['cardsInThisBlock', 'useChildPages'])));
}
$r = $noModeFields($hostBlock, ['entries', 'richText', 'cardsInThisBlock', 'useChildPages']);
check('host-parent children mode: useChildPages => true when the field exists', [true, 'automatic'], [
    $r['matrixData']['new1']['fields']['useChildPages'] ?? null, $r['matrixData']['new1']['fields']['cardsInThisBlock'] ?? null,
]);
check('mode fields reported once per block', 1, count(array_keys($r['blockReport'][0]['fields'], 'useChildPages', true)));

// Single selected page: no nested card row, no useEntryCardDetails; pass 2 writes entries.
$single = $standaloneBuilder()->build([[
    'type'   => 'cards',
    'fields' => ['mode' => 'pages', 'cards' => [['page' => ['slug' => 'rooms', 'id' => 7]]]],
]], false, 'home', [], '', 42);
$singleFields = $single['matrixData']['new1']['fields'];
check(
    'pages mode, single page: automatic + deferred ref, no manual card row',
    ['automatic', false, [['slug' => 'rooms', 'id' => 7]], false, false],
    [
        $singleFields['cardsInThisBlock'] ?? null,
        $singleFields['useChildPages'] ?? null,
        $single['cardRefs'][0]['refs'] ?? null,
        array_key_exists('entryCards', $singleFields),
        isset($single['cardRefs'][0]['singlePageMode']),
    ],
);

// Every non-writing outcome for a still-present cards block prunes its cards.
$cardsDouble->pruneBlockCalls = [];
$standaloneBuilder()->build([[
    'type' => 'cards', 'id' => 'Cards-3',
    'fields' => ['mode' => 'children', 'parent' => ['slug' => '', 'id' => null], 'intro' => []],
]], false, 'home', [], '', 42);
check('children mode, empty parent slug (not host): pruned in pass 1', [[42, 'Cards-3', 0, false]], $cardsDouble->pruneBlockCalls);

$cardsDouble->pruneBlockCalls = [];
$standaloneBuilder()->build([[
    'type' => 'cards', 'id' => 'Cards-4',
    'fields' => ['mode' => 'children'],
]], false, 'home', [], '', 42);
check('children mode, host parent: pruned in pass 1', [[42, 'Cards-4', 0, false]], $cardsDouble->pruneBlockCalls);

$cardsDouble->pruneBlockCalls = [];
$standaloneBuilder()->build([$detectedCardsBlock], false, 'home', [], '', 42);
check('detected mode: rewritten, not pruned by block', [], $cardsDouble->pruneBlockCalls);

// Author for new cards: owner page's author, else first admin, else none.
check('author: owner author wins', 7, \matrixcreate\contentiqimporter\services\CardsService::chooseAuthorId(7, 1));
check('author: falls back to first admin', 1, \matrixcreate\contentiqimporter\services\CardsService::chooseAuthorId(null, 1));
check('author: owner id 0 treated as none', 1, \matrixcreate\contentiqimporter\services\CardsService::chooseAuthorId(0, 1));
check('author: neither → null (cards not created, warned)', null, \matrixcreate\contentiqimporter\services\CardsService::chooseAuthorId(null, null));

// Children prose fallback produces standalone specs through the same extractor.
$fallbackProse = [
    ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Lead-in.']]],
    ['type' => 'heading', 'level' => 3, 'text' => 'First'],
    ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'One.']]],
    ['type' => 'ctaButton', 'label' => 'Go', 'url' => '/go'],
    ['type' => 'heading', 'level' => 3, 'text' => 'Second'],
    ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Two.']]],
];
$fb = $standaloneBuilder()->buildChildrenFallbackCardSpecs($fallbackProse);
check('children fallback specs: count + intro', [2, '<p>Lead-in.</p>'], [$fb['cardCount'], $fb['introHtml']]);
check('children fallback specs: titles + body + link', ['First', '<p>One.</p>', 'Go', 'Second', []], [
    $fb['specs'][0]['title'],
    $fb['specs'][0]['fields']['cardText'],
    $fb['specs'][0]['fields']['cardLink'][0]['linkText'] ?? null,
    $fb['specs'][1]['title'],
    $fb['specs'][1]['fields']['cardLink'],
]);
check('children fallback specs: no repeating pattern → none', 0, $standaloneBuilder()->buildChildrenFallbackCardSpecs([['type' => 'heading', 'level' => 3, 'text' => 'Only']])['cardCount']);
check('children fallback legacy rows unchanged', 2, $standaloneBuilder()->buildChildrenFallbackCards($fallbackProse)['cardCount']);

// blockOverrides replacing `cards` without a `standalone` key keeps the nested behaviour.
$cardsDouble->syncCalls = [];
$overrideBuilder = new \matrixcreate\contentiqimporter\services\MatrixBuilder();
$defaultsForOverride = require __DIR__ . '/../src/config/defaults.php';
$legacyCards = $defaultsForOverride['cards'];
unset($legacyCards['standalone']);
$overrideBuilder->prepare(['blockOverrides' => ['cards' => $legacyCards]]);
$overrideBuilder->entryTypeFieldProbe = static fn(string $t, string $h): bool => $t === 'entryCards';
$built = $overrideBuilder->build([$detectedCardsBlock], false, 'home', [], '', 42);
check('override without standalone key: legacy nested cards, nothing synced', ['manual', 0], [$built['matrixData']['new1']['fields']['cardsInThisBlock'] ?? null, count($cardsDouble->syncCalls)]);

\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = $previousCardsPlugin;

// -----------------------------------------------------------------------------
// MatrixBuilder — image_gallery block mapping (Phase 1 images mode + Phase 2
// "Choose Folder" mode).
//
// Phase 1 added no new handler code: defaults.php's 'image_gallery' entry
// reused the existing 'images' (_handleImages()) and 'nodes' (_handleNodes())
// handlers verbatim — the same pairing 'custom' already uses. Phase 2 adds
// two: 'gallerySource' (maps the neutral wire 'images'|'folder' to Craft's
// imageSource dropdown's 'images'|'folders') and 'assetFolder' (resolves a
// folder-mode gallery's target folder to its Craft UID, gated on
// assetFolderStrategy 'sitemap'). See
// ~/.claude/plans/contentiq-image-gallery-block.md §6/§9 R9.
//
// The 'sitemap' cases below exercise AssetFolderPath::withSubfolder()'s real
// (non-injected) sanitizer via _handleAssetFolder(), same as
// ImportService's per-item-folder-override test further down — needs the
// assets-helper-stub loaded first (see that section's own comment).
// -----------------------------------------------------------------------------
echo "\nMatrixBuilder — image_gallery block mapping\n";

require_once __DIR__ . '/fixtures/assets-helper-stub.php';

$galleryImages = new class {
    public array $calls = [];
    /** @var \Closure|null Set per-test to control resolveFolderByPath()'s return. */
    public ?\Closure $resolveFolderByPathFn = null;
    public ?string $preparedFolderPath = 'contentiq/homepage';
    public $preparedVolume;

    public function claimFailureReport(array $file): bool { return true; }
    public function forgetFailureReports(): void {}
    public function importFromField($item, $dryRun = false, $folderPathOverride = null)
    {
        $this->calls[] = $item;
        return ['id' => 900 + count($this->calls), 'filename' => $item['key'] ?? '', 'reused' => false, 'warning' => null];
    }

    public function getPreparedFolderPath(): ?string
    {
        return $this->preparedFolderPath;
    }

    public function getPreparedVolume()
    {
        return $this->preparedVolume;
    }

    public function resolveFolderByPath(string $path, bool $dryRun)
    {
        return $this->resolveFolderByPathFn !== null ? ($this->resolveFolderByPathFn)($path, $dryRun) : null;
    }
};

// Stand-in VolumeFolder — only the properties _handleAssetFolder() reads.
$makeFolder = static fn(int $id, string $uid, int $volumeId) => new class($id, $uid, $volumeId) {
    public function __construct(public int $id, public string $uid, public int $volumeId)
    {
    }
};
$preparedVolume = new class {
    public int $id = 5;
};
$galleryImages->preparedVolume = $preparedVolume;

$galleryPlugin = new class {
    public $nodes;
    public $images;
    public $imports;
};
$galleryPlugin->nodes   = new \matrixcreate\contentiqimporter\services\NodesRenderer();
$galleryPlugin->images  = $galleryImages;
$galleryPlugin->imports = $fakeImports;

\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = $galleryPlugin;

/**
 * Builds one image_gallery block against a given config (assetFolderStrategy
 * etc) and fields.
 */
$buildGalleryBlock = static function(array $fields, array $config = ['blockOverrides' => []], bool $dryRun = false, bool $hasActionButtons = true): array {
    $builder = new \matrixcreate\contentiqimporter\services\MatrixBuilder();
    $builder->prepare($config);
    // Layout probe: the current starter's imageGallery has actionButtons.
    $builder->entryTypeFieldProbe = static fn(string $type, string $handle): bool => $hasActionButtons && $type === 'imageGallery' && $handle === 'actionButtons';

    return $builder->build([['type' => 'image_gallery', 'fields' => $fields]], $dryRun);
};

// --- Images mode (Phase 1 shape) --------------------------------------------
$imagesModeBuilt = $buildGalleryBlock([
    'source' => 'images',
    'folder' => null,
    'images' => [
        ['key' => '48/2230/a.jpg', 'url' => 'https://example.test/a.jpg', 'alt' => '', 'credit' => '', 'caption' => ''],
        ['key' => '48/2230/b.jpg', 'url' => 'https://example.test/b.jpg', 'alt' => '', 'credit' => '', 'caption' => ''],
    ],
    'nodes' => [
        ['type' => 'heading', 'level' => 2, 'text' => 'Our work'],
    ],
]);

check('image_gallery outer type', 'imageGallery', $imagesModeBuilt['matrixData']['new1']['type'] ?? null);
check(
    'image_gallery richText renders the nodes field',
    '<h2>Our work</h2>',
    $imagesModeBuilt['matrixData']['new1']['fields']['richText'] ?? null,
);
check(
    'image_gallery images field resolves one id per image, no cap',
    [901, 902],
    $imagesModeBuilt['matrixData']['new1']['fields']['images'] ?? null,
);
check(
    "images mode: gallerySource maps 'images' → 'images'",
    'images',
    $imagesModeBuilt['matrixData']['new1']['fields']['imageSource'] ?? null,
);
check(
    'images mode: assetFolder stays null — no folder value on the wire',
    null,
    $imagesModeBuilt['matrixData']['new1']['fields']['assetFolder'] ?? null,
);
check(
    'image_gallery emits the four mapped Craft fields plus the actionButtons clear',
    ['imageSource', 'images', 'assetFolder', 'richText', 'actionButtons'],
    array_keys($imagesModeBuilt['matrixData']['new1']['fields'] ?? []),
);
check('image_gallery block not skipped', [false], array_column($imagesModeBuilt['blockReport'], 'skipped'));

// Buttons (1.41.0): ctaButtons are lifted out of the richText into actionButtons.
$galleryButtonsBuilt = $buildGalleryBlock([
    'source' => 'images',
    'folder' => null,
    'images' => [],
    'nodes'  => [
        ['type' => 'heading', 'level' => 2, 'text' => 'Our work'],
        ['type' => 'ctaButton', 'label' => 'Mid', 'url' => '/mid'],
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'After.']]],
        ['type' => 'ctaButton', 'label' => 'End', 'url' => '/end', 'target' => '_blank'],
    ],
]);
$galleryButtonsFields = $galleryButtonsBuilt['matrixData']['new1']['fields'] ?? [];
check('image_gallery buttons: no anchors left in richText', false, str_contains((string)($galleryButtonsFields['richText'] ?? ''), '<a'));
check('image_gallery buttons: non-button content still renders', true, str_contains((string)($galleryButtonsFields['richText'] ?? ''), 'Our work'));
check(
    'image_gallery buttons: actionButtons in source order (mid-flow moves to the bottom)',
    ['Mid', 'End'],
    array_map(static fn(array $r): ?string => $r['fields']['actionButton'][0]['linkText'] ?? null, array_values($galleryButtonsFields['actionButtons'] ?? [])),
);
check('image_gallery buttons: target kept', true, $galleryButtonsFields['actionButtons']['new2']['fields']['actionButton'][0]['newWindow'] ?? null);
check('images mode: no warnings', [], $imagesModeBuilt['warnings']);
// Old layout (no actionButtons): anchors stay inline, no Matrix key, one warning.
$galleryOldNodes = [
    ['type' => 'heading', 'level' => 2, 'text' => 'Our work'],
    ['type' => 'ctaButton', 'label' => 'Mid', 'url' => '/mid'],
    ['type' => 'ctaButton', 'label' => 'End', 'url' => '/end'],
];
$galleryOldBuilt = $buildGalleryBlock(['source' => 'images', 'folder' => null, 'images' => [], 'nodes' => $galleryOldNodes], ['blockOverrides' => []], false, false);
$galleryOldFields = $galleryOldBuilt['matrixData']['new1']['fields'] ?? [];
check('image_gallery old layout: anchors remain in richText', 2, substr_count((string)($galleryOldFields['richText'] ?? ''), '<a'));
check('image_gallery old layout: no actionButtons key', false, array_key_exists('actionButtons', $galleryOldFields));
check('image_gallery old layout: exactly one warning', 1, count(array_filter($galleryOldBuilt['warnings'], static fn(string $w): bool => str_contains($w, "no 'actionButtons' field"))));
$galleryOldNoBtn = $buildGalleryBlock(['source' => 'images', 'folder' => null, 'images' => [], 'nodes' => [$galleryOldNodes[0]]], ['blockOverrides' => []], false, false);
check('image_gallery old layout, no buttons: no warning, no key', [[], false], [$galleryOldNoBtn['warnings'], array_key_exists('actionButtons', $galleryOldNoBtn['matrixData']['new1']['fields'] ?? [])]);
$galleryNewNoBtn = $buildGalleryBlock(['source' => 'images', 'folder' => null, 'images' => [], 'nodes' => [$galleryOldNodes[0]]]);
check('image_gallery new layout, no buttons: actionButtons cleared with []', [], $galleryNewNoBtn['matrixData']['new1']['fields']['actionButtons'] ?? 'MISSING');


// --- Folder mode, 'sitemap' strategy, folder resolves -----------------------
$galleryImages->calls                  = [];
$galleryImages->preparedFolderPath     = 'contentiq/homepage';
$galleryImages->resolveFolderByPathFn  = function(string $path, bool $dryRun) use ($makeFolder) {
    return $path === 'contentiq/homepage/product-category-grid'
        ? $makeFolder(42, 'folder-uid-42', 5)
        : null;
};

$folderModeBuilt = $buildGalleryBlock(
    ['source' => 'folder', 'folder' => 'Product Category Grid', 'images' => [], 'nodes' => []],
    ['blockOverrides' => [], 'assetFolderStrategy' => 'sitemap'],
);

check(
    "folder mode: gallerySource maps 'folder' → 'folders'",
    'folders',
    $folderModeBuilt['matrixData']['new1']['fields']['imageSource'] ?? null,
);
check(
    'folder mode: assetFolder resolves to the folder UID',
    'folder-uid-42',
    $folderModeBuilt['matrixData']['new1']['fields']['assetFolder'] ?? null,
);
check(
    'folder mode: images field emits empty array (wire images[] is [])',
    [],
    $folderModeBuilt['matrixData']['new1']['fields']['images'] ?? 'MISSING',
);
check('folder mode: no warnings on a clean resolve', [], $folderModeBuilt['warnings']);

// --- Folder mode, 'flat' strategy (default) — guarded, no wrong folder -----
$galleryImages->calls = [];
$flatGuardBuilt = $buildGalleryBlock(
    ['source' => 'folder', 'folder' => 'Product Category Grid', 'images' => [], 'nodes' => []],
    ['blockOverrides' => []], // no assetFolderStrategy key → defaults 'flat'
);

check(
    "flat guard: assetFolder stays null under 'flat' — never a wrong shared folder",
    null,
    $flatGuardBuilt['matrixData']['new1']['fields']['assetFolder'] ?? null,
);
check('flat guard: warns exactly once', 1, count($flatGuardBuilt['warnings']));
check(
    "flat guard: warning names the folder and 'sitemap'",
    true,
    isset($flatGuardBuilt['warnings'][0])
        && str_contains($flatGuardBuilt['warnings'][0], 'Product Category Grid')
        && str_contains($flatGuardBuilt['warnings'][0], 'sitemap'),
);

// --- Folder mode, dry run, folder not yet resolvable — silent null ---------
$galleryImages->calls                 = [];
$galleryImages->resolveFolderByPathFn = fn(string $path, bool $dryRun) => null; // not-yet-existing

$dryRunGalleryBuilt = $buildGalleryBlock(
    ['source' => 'folder', 'folder' => 'Brand New Folder', 'images' => [], 'nodes' => []],
    ['blockOverrides' => [], 'assetFolderStrategy' => 'sitemap'],
    dryRun: true,
);

check(
    'dry run: unresolvable folder stays null',
    null,
    $dryRunGalleryBuilt['matrixData']['new1']['fields']['assetFolder'] ?? null,
);
check('dry run: no warning for a not-yet-existing folder', [], $dryRunGalleryBuilt['warnings']);

// --- Folder mode, real run, folder resolves outside the expected volume ----
$galleryImages->calls                 = [];
$galleryImages->resolveFolderByPathFn = fn(string $path, bool $dryRun) => $makeFolder(99, 'wrong-volume-uid', 7); // volume 7, expected 5

$wrongVolumeBuilt = $buildGalleryBlock(
    ['source' => 'folder', 'folder' => 'Product Category Grid', 'images' => [], 'nodes' => []],
    ['blockOverrides' => [], 'assetFolderStrategy' => 'sitemap'],
);

check(
    'wrong volume: assetFolder stays null rather than trusting a cross-volume UID',
    null,
    $wrongVolumeBuilt['matrixData']['new1']['fields']['assetFolder'] ?? null,
);
check('wrong volume: warns once', 1, count($wrongVolumeBuilt['warnings']));

// Restore the shared plugin double for anything below that still depends on it.
\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = $fakePlugin;

// -----------------------------------------------------------------------------
// ImportService — §7.5 hero shape probe; §7.6/§7.6.1 legacy-field clearing /
// Body-Text-content replacement (rulings O2/O4) and its guard-2 "was this
// previously non-empty" warnings.
//
// These are exercised through private methods via Reflection rather than the
// full importPage()/​_importCollectionChild() pipeline, because that pipeline
// is inseparable from live Craft (Entry::find(), Craft::$app->entries,
// saveElement()...). Each method under test here was deliberately kept pure
// (or reduced to the minimal Craft surface — FieldLayout::getFieldByHandle())
// specifically so the actual judgement calls — which hero shape, whether to
// clear, replace, or warn — are unit-testable without a Craft bootstrap. See
// tests/fixtures/craft-stubs.php for the FieldLayout/ContentBlock stand-ins.
// -----------------------------------------------------------------------------
echo "\nImportService — hero shape probe (§7.5)\n";

require __DIR__ . '/../src/services/ImportService.php';

$importService = new \matrixcreate\contentiqimporter\services\ImportService();

/**
 * Invokes a private/protected method via Reflection — this test file has no
 * Craft bootstrap to construct these services through their public API alone.
 */
function callPrivate(object $obj, string $method, array $args = []): mixed
{
    // No setAccessible() call — private methods have been reflection-callable
    // without it since PHP 8.1; setAccessible() itself is deprecated as of 8.5.
    return (new ReflectionMethod($obj, $method))->invokeArgs($obj, $args);
}

$contentBlockLayout = new \craft\models\FieldLayout([
    'hero' => new \craft\fields\ContentBlock(),
]);
check(
    "'hero' field is a ContentBlock instance → contentblock shape",
    'contentblock',
    callPrivate($importService, '_detectHeroShape', [$contentBlockLayout]),
);

$flatLayout = new \craft\models\FieldLayout([
    'heroTitle' => new class {}, // any field object — not a ContentBlock
]);
check(
    "flat 'heroTitle' field, no ContentBlock 'hero' → flat shape",
    'flat',
    callPrivate($importService, '_detectHeroShape', [$flatLayout]),
);

$neitherLayout = new \craft\models\FieldLayout([]);
check(
    'neither shape present on layout → falls back to contentblock',
    'contentblock',
    callPrivate($importService, '_detectHeroShape', [$neitherLayout]),
);

check(
    'no field layout given → falls back to contentblock',
    'contentblock',
    callPrivate($importService, '_detectHeroShape', [null]),
);

// End-to-end through _buildHeroField() — same hero block, both shapes, wired
// through the real image/nodes/LinkHelper machinery (fakeImages/nodes reused
// from the MatrixBuilder fixture above).
$heroBlock = [
    'fields' => [
        'heading'    => ['level' => 1, 'text' => 'Welcome'],
        'subheading' => ['level' => 2, 'text' => 'Subtitle'],
        'body'       => 'Body text.',
        'image'      => ['key' => 'k1', 'url' => 'https://example.com/hero.jpg', 'alt' => 'Hero'],
        'buttons'    => [
            ['text' => 'Learn more', 'url' => 'https://example.com/learn', 'target' => '_blank'],
        ],
    ],
];

$contentBlockHero = callPrivate($importService, '_buildHeroField', [$heroBlock, false, $contentBlockLayout]);
check('contentblock shape: enableHero', true, $contentBlockHero['enableHero'] ?? null);
check('contentblock shape: heading nested under hero.fields', '<h1>Welcome</h1>', $contentBlockHero['hero']['fields']['heading'] ?? null);
check('contentblock shape: richText nested under hero.fields', '<h2>Subtitle</h2><p>Body text.</p>', $contentBlockHero['hero']['fields']['richText'] ?? null);
check('contentblock shape: no flat heroTitle key written', false, array_key_exists('heroTitle', $contentBlockHero));

$flatHero = callPrivate($importService, '_buildHeroField', [$heroBlock, false, $flatLayout]);
check('flat shape: enableHero', true, $flatHero['enableHero'] ?? null);
check('flat shape: heroTitle (not nested)', '<h1>Welcome</h1>', $flatHero['heroTitle'] ?? null);
check('flat shape: heroRichText (not nested)', '<h2>Subtitle</h2><p>Body text.</p>', $flatHero['heroRichText'] ?? null);
check(
    'flat shape: heroActionButtons carries the button',
    'https://example.com/learn',
    $flatHero['heroActionButtons']['new1']['fields']['actionButton'][0]['linkValue'] ?? null,
);
check(
    'flat shape: heroActionButtons button carries newWindow from target=_blank',
    true,
    $flatHero['heroActionButtons']['new1']['fields']['actionButton'][0]['newWindow'] ?? null,
);
check('flat shape: no nested hero key written', false, array_key_exists('hero', $flatHero));
check('flat shape: heroMobileImage absent (no mobile_image on the block)', false, array_key_exists('heroMobileImage', $flatHero));
check('flat shape: no heroStyle key written (out of scope for flat sites)', false, array_key_exists('heroStyle', $flatHero));

// -----------------------------------------------------------------------------
echo "\nImportService — heroStyle mapping (ContentBlock shape only)\n";

// Destination layout that DOES have heroStyle on the 'hero' ContentBlock's own
// nested field layout (current Craft Starter shape).
$heroInnerLayoutWithStyle = new \craft\models\FieldLayout(['heroStyle' => new class {}]);
$contentBlockLayoutWithStyle = new \craft\models\FieldLayout([
    'hero' => new \craft\fields\ContentBlock($heroInnerLayoutWithStyle),
]);

// Destination layout WITHOUT heroStyle — simulates an older starter-based site
// that predates the field. getFieldLayout() still returns a real (empty)
// FieldLayout here, same as live Craft always does — the missing piece is the
// heroStyle handle on it, not the layout object itself.
$heroInnerLayoutNoStyle = new \craft\models\FieldLayout([]);
$contentBlockLayoutNoStyle = new \craft\models\FieldLayout([
    'hero' => new \craft\fields\ContentBlock($heroInnerLayoutNoStyle),
]);

$heroBlockTextOnly = $heroBlock;
$heroBlockTextOnly['fields']['hero_style'] = 'textOnly';

$heroBlockNoKey = $heroBlock; // no 'hero_style' key at all — older ContentIQ instances

$heroBlockGarbage = $heroBlock;
$heroBlockGarbage['fields']['hero_style'] = 'bananas';

check(
    "hero_style: 'textOnly' maps to heroStyle => 'textOnly'",
    'textOnly',
    callPrivate($importService, '_buildHeroField', [$heroBlockTextOnly, false, $contentBlockLayoutWithStyle])['hero']['fields']['heroStyle'] ?? null,
);
check(
    'missing hero_style key defaults heroStyle to textImage',
    'textImage',
    callPrivate($importService, '_buildHeroField', [$heroBlockNoKey, false, $contentBlockLayoutWithStyle])['hero']['fields']['heroStyle'] ?? null,
);
check(
    "garbage hero_style value ('bananas') falls back to textImage",
    'textImage',
    callPrivate($importService, '_buildHeroField', [$heroBlockGarbage, false, $contentBlockLayoutWithStyle])['hero']['fields']['heroStyle'] ?? null,
);
check(
    'no field layout given (null) still defaults heroStyle to textImage — assume present',
    'textImage',
    callPrivate($importService, '_buildHeroField', [$heroBlockNoKey, false, null])['hero']['fields']['heroStyle'] ?? null,
);

$heroOnOldSite = callPrivate($importService, '_buildHeroField', [$heroBlockTextOnly, false, $contentBlockLayoutNoStyle]);
check(
    'compatibility guard: heroStyle omitted entirely when destination layout lacks the field (no crash)',
    false,
    array_key_exists('heroStyle', $heroOnOldSite['hero']['fields'] ?? []),
);
check(
    'compatibility guard: other hero fields are unaffected',
    '<h1>Welcome</h1>',
    $heroOnOldSite['hero']['fields']['heading'] ?? null,
);

// -----------------------------------------------------------------------------
echo "\nImportService — hero carousel (media_mode)\n";

// Recording ImageImportService double: every importFromField() call is logged
// and returns a deterministic id; an item keyed 'bad' resolves to a null id.
$carouselImages = new class {
    public array $calls = [];
    public function claimFailureReport(array $file): bool { return true; }
    public function forgetFailureReports(): void {}
    public function importFromField($item, $dryRun = false)
    {
        $this->calls[] = $item['key'] ?? '';
        if (($item['key'] ?? '') === 'bad') {
            return ['id' => null, 'filename' => '', 'reused' => false, 'warning' => 'bad image dropped'];
        }
        return ['id' => 500 + count($this->calls), 'filename' => $item['key'] ?? '', 'reused' => false, 'warning' => null];
    }
};
$carouselPlugin = new class {
    public $nodes;
    public $images;
    public $imports;
};
$carouselPlugin->nodes   = $fakePlugin->nodes;
$carouselPlugin->images  = $carouselImages;
$carouselPlugin->imports = $fakePlugin->imports;
\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = $carouselPlugin;

$mkItem = static fn(string $k): array => ['key' => $k, 'url' => "https://example.com/{$k}.jpg", 'alt' => $k];

$carouselInner = new \craft\models\FieldLayout([
    'heroStyle'             => new class {},
    'heroMediaMode'         => new class {},
    'heroCarouselDesktopImages' => new class {},
    'heroCarouselMobileImages'  => new class {},
]);
$carouselLayout = new \craft\models\FieldLayout(['hero' => new \craft\fields\ContentBlock($carouselInner)]);

$carouselHero = [
    'fields' => [
        'heading'                => ['level' => 1, 'text' => 'Welcome'],
        'hero_style'             => 'textImage',
        'media_mode'             => 'carousel',
        'image'                  => [],
        'mobile_image'           => [],
        'carousel_images'        => [$mkItem('d1'), $mkItem('bad'), $mkItem('d2')],
        'carousel_mobile_images' => [$mkItem('m1')],
    ],
];

$res = ['warnings' => []];
$out = callPrivate($importService, '_buildHeroField', [$carouselHero, false, $carouselLayout, &$res]);
$f   = $out['hero']['fields'] ?? [];
check('carousel: heroMediaMode written as carousel', 'carousel', $f['heroMediaMode'] ?? null);
check('carousel: desktop ids in payload order, null skipped', [501, 503], $f['heroCarouselDesktopImages'] ?? null);
check('carousel: mobile ids', [504], $f['heroCarouselMobileImages'] ?? null);
check('carousel: desktopImage/mobileImage not written (empty shapes)', [false, false], [array_key_exists('desktopImage', $f), array_key_exists('mobileImage', $f)]);
check('carousel: item warning reaches the page report', ['bad image dropped'], $res['warnings']);

// Config handle overrides.
$overrideInner = new \craft\models\FieldLayout([
    'mode' => new class {}, 'deskPics' => new class {}, 'mobPics' => new class {},
]);
$overrideLayout = new \craft\models\FieldLayout(['hero' => new \craft\fields\ContentBlock($overrideInner)]);
$carouselImages->calls = [];
$res = ['warnings' => []];
$out = callPrivate($importService, '_buildHeroField', [$carouselHero, false, $overrideLayout, &$res, [
    'heroMediaModeField' => 'mode', 'heroCarouselDesktopField' => 'deskPics', 'heroCarouselMobileField' => 'mobPics',
]]);
check('config override: handles used', ['carousel', [501, 503], [504]], [
    $out['hero']['fields']['mode'] ?? null, $out['hero']['fields']['deskPics'] ?? null, $out['hero']['fields']['mobPics'] ?? null,
]);
check('config override: only the item warning (no missing-field warning)', ['bad image dropped'], $res['warnings']);

// singleImage: today's fields + empty carousel arrays, mode written.
$carouselImages->calls = [];
$singleHero = $carouselHero;
$singleHero['fields']['media_mode']             = 'singleImage';
$singleHero['fields']['image']                  = $mkItem('hero');
$singleHero['fields']['carousel_images']        = [];
$singleHero['fields']['carousel_mobile_images'] = [];
$f = callPrivate($importService, '_buildHeroField', [$singleHero, false, $carouselLayout])['hero']['fields'] ?? [];
check('singleImage: heroMediaMode singleImage', 'singleImage', $f['heroMediaMode'] ?? null);
check('singleImage: desktopImage as today', [501], $f['desktopImage'] ?? null);
check('singleImage: carousel arrays cleared', [[], []], [$f['heroCarouselDesktopImages'] ?? null, $f['heroCarouselMobileImages'] ?? null]);

// Absent / garbage media_mode → singleImage, carousel items ignored.
$carouselImages->calls = [];
$absentHero = $singleHero;
unset($absentHero['fields']['media_mode']);
check('absent media_mode → singleImage', 'singleImage', callPrivate($importService, '_buildHeroField', [$absentHero, false, $carouselLayout])['hero']['fields']['heroMediaMode'] ?? null);
$garbageHero = $singleHero;
$garbageHero['fields']['media_mode'] = 'bananas';
$garbageHero['fields']['carousel_images'] = [$mkItem('x1')];
$carouselImages->calls = [];
$f = callPrivate($importService, '_buildHeroField', [$garbageHero, false, $carouselLayout])['hero']['fields'] ?? [];
check('garbage media_mode → singleImage', 'singleImage', $f['heroMediaMode'] ?? null);
check('garbage media_mode: carousel items not imported, array []', [['hero'], []], [$carouselImages->calls, $f['heroCarouselDesktopImages'] ?? null]);

// Missing field → one warning naming the handles, fallback, no carousel imports.
$partialInner = new \craft\models\FieldLayout([
    'heroStyle' => new class {}, 'heroMediaMode' => new class {}, 'heroCarouselDesktopImages' => new class {},
]);
$partialLayout = new \craft\models\FieldLayout(['hero' => new \craft\fields\ContentBlock($partialInner)]);
$carouselImages->calls = [];
$res = ['warnings' => []];
$f = callPrivate($importService, '_buildHeroField', [$carouselHero, false, $partialLayout, &$res])['hero']['fields'] ?? [];
check(
    'missing carousel field: one warning naming the missing handle',
    ["Hero media_mode is 'carousel' but the hero field is missing heroCarouselMobileImages; carousel images were skipped and the hero falls back to single-image mode."],
    $res['warnings'],
);
check('missing carousel field: nothing imported', [], $carouselImages->calls);
check('missing carousel field: mode falls back to singleImage, existing array cleared', ['singleImage', [], false], [
    $f['heroMediaMode'] ?? null, $f['heroCarouselDesktopImages'] ?? null, array_key_exists('heroCarouselMobileImages', $f),
]);

$oldInner = new \craft\models\FieldLayout(['heroStyle' => new class {}]);
$oldLayout = new \craft\models\FieldLayout(['hero' => new \craft\fields\ContentBlock($oldInner)]);
$res = ['warnings' => []];
$f = callPrivate($importService, '_buildHeroField', [$carouselHero, false, $oldLayout, &$res])['hero']['fields'] ?? [];
check('old site: warns once naming all three handles', 1, count($res['warnings']));
check('old site: warning lists every handle', true, str_contains($res['warnings'][0] ?? '', 'heroMediaMode, heroCarouselDesktopImages, heroCarouselMobileImages'));
check('old site: no carousel handles written (no crash)', [false, false, false], [
    array_key_exists('heroMediaMode', $f), array_key_exists('heroCarouselDesktopImages', $f), array_key_exists('heroCarouselMobileImages', $f),
]);

// textOnly + carousel → no images at all.
$carouselImages->calls = [];
$textOnlyHero = $carouselHero;
$textOnlyHero['fields']['hero_style'] = 'textOnly';
$f = callPrivate($importService, '_buildHeroField', [$textOnlyHero, false, $carouselLayout])['hero']['fields'] ?? [];
check('textOnly + carousel: no images imported', [], $carouselImages->calls);
check('textOnly + carousel: arrays empty', [[], []], [$f['heroCarouselDesktopImages'] ?? null, $f['heroCarouselMobileImages'] ?? null]);

// Flat shape + carousel → warning, nothing imported, no carousel keys.
$carouselImages->calls = [];
$res = ['warnings' => []];
$flatOut = callPrivate($importService, '_buildHeroField', [$carouselHero, false, $flatLayout, &$res]);
check(
    'flat shape + carousel: warns',
    ["Hero media_mode is 'carousel' but this entry type uses the flat hero shape, which has no carousel support; carousel images were skipped."],
    $res['warnings'],
);
check('flat shape + carousel: nothing imported', [], $carouselImages->calls);
check('flat shape + carousel: no carousel keys', false, array_key_exists('heroMediaMode', $flatOut) || array_key_exists('heroCarouselDesktopImages', $flatOut));

// Empty hero block with only media_mode stays untouched.
check('media_mode alone does not make an empty hero non-empty', null, callPrivate($importService, '_buildHeroField', [['fields' => ['media_mode' => 'singleImage']], false, $carouselLayout]));

// -----------------------------------------------------------------------------
echo "\nImportService — hero video (hero_style 'video', schema 1.5.0, R2: two videos + two poster frames)\n";

// Recording double with the per-call $maxBytes parameter. Keys 'big' / 'fail'
// resolve to null (the oversize and download-failure shapes — _download()
// returns null for both and only logs). Ids are 700 + call order.
$videoImages = new class {
    public array $calls = [];
    public function claimFailureReport(array $file): bool { return true; }
    public function forgetFailureReports(): void {}
    public function importFromField($item, $dryRun = false, $folderPathOverride = null, $maxBytes = null)
    {
        $this->calls[] = [$item['key'] ?? '', $maxBytes];
        if (in_array($item['key'] ?? '', ['big', 'fail', 'badposter'], true)) {
            return null;
        }
        return ['id' => 700 + count($this->calls), 'filename' => $item['key'] ?? '', 'reused' => false,
            'warning' => ($item['key'] ?? '') === 'healed' ? 'Asset map entry for healed.mp4 was self-healed' : null];
    }
};
$videoPlugin = new class {
    public $nodes;
    public $images;
    public $imports;
};
$videoPlugin->nodes   = $fakePlugin->nodes;
$videoPlugin->images  = $videoImages;
$videoPlugin->imports = $fakePlugin->imports;
\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = $videoPlugin;

$videoInner = new \craft\models\FieldLayout([
    'heroStyle' => new class {}, 'heroMediaMode' => new class {}, 'heroCarouselDesktopImages' => new class {},
    'heroCarouselMobileImages' => new class {},
    'desktopVideo' => new class {}, 'mobileVideo' => new class {}, 'desktopPosterFrame' => new class {}, 'mobilePosterFrame' => new class {},
]);
$videoLayout = new \craft\models\FieldLayout(['hero' => new \craft\fields\ContentBlock($videoInner)]);
$noVideoInner = new \craft\models\FieldLayout([
    'heroStyle' => new class {}, 'heroMediaMode' => new class {}, 'heroCarouselDesktopImages' => new class {},
    'heroCarouselMobileImages' => new class {},
]);
$noVideoLayout = new \craft\models\FieldLayout(['hero' => new \craft\fields\ContentBlock($noVideoInner)]);

$vAsset  = static fn(string $k): array => ['key' => $k, 'url' => "https://example.com/{$k}.mp4", 'mime' => 'video/mp4', 'filename' => "{$k}.mp4"];
$vPoster = static fn(string $k): array => ['key' => $k, 'url' => "https://example.com/{$k}.jpg", 'alt' => $k, 'credit' => null, 'caption' => null];
// textMediaVideoShape: asset/poster independently nullable.
$vShape  = static fn(?string $asset, ?string $poster = null): array => [
    'source' => 'asset', 'asset' => $asset === null ? null : $vAsset($asset), 'url' => null,
    'poster' => $poster === null ? null : $vPoster($poster),
];
$mkVideoHero = static fn(array $video, array $over = []): array => ['fields' => $over + [
    'heading'      => ['level' => 1, 'text' => 'Welcome'],
    'hero_style'   => 'video',
    'media_mode'   => 'singleImage',
    'image'        => ['key' => 'heroimg', 'url' => 'https://example.com/heroimg.jpg', 'alt' => 'h'],
    'video'        => $video,
]];
$heroRes = static fn(): array => ['title' => 'Home', 'warnings' => []];
$fieldsOf = static fn(array $hero, ?\craft\models\FieldLayout $layout, array &$res, array $config = [], bool $dry = false): array
    => callPrivate($importService, '_buildHeroField', [$hero, $dry, $layout, &$res, $config])['hero']['fields'] ?? [];
$four = static fn(array $f): array => [$f['desktopVideo'] ?? 'MISSING', $f['mobileVideo'] ?? 'MISSING', $f['desktopPosterFrame'] ?? 'MISSING', $f['mobilePosterFrame'] ?? 'MISSING'];

// Both videos + both posters. Call order: hero image 701, desktop 702, mobile 703, d-poster 704, m-poster 705.
$videoImages->calls = [];
$res = $heroRes();
$f = $fieldsOf($mkVideoHero(['desktop' => $vShape('dclip', 'dposter'), 'mobile' => $vShape('mclip', 'mposter')]), $videoLayout, $res);
check('both videos + posters: heroStyle video', 'video', $f['heroStyle'] ?? null);
check('both videos + posters: four fields written', [[702], [703], [704], [705]], $four($f));
check('both videos + posters: hero image still written', [701], $f['desktopImage'] ?? null);
check('both videos + posters: each video downloaded with the 50 MiB cap, posters uncapped', [['heroimg', null], ['dclip', 52428800], ['mclip', 52428800], ['dposter', null], ['mposter', null]], $videoImages->calls);
check('both videos + posters: heroMediaMode singleImage, no warnings', ['singleImage', []], [$f['heroMediaMode'] ?? null, $res['warnings']]);

// Desktop only (mobile null).
$res = $heroRes();
$f = $fieldsOf($mkVideoHero(['desktop' => $vShape('dclip', 'dposter'), 'mobile' => null]), $videoLayout, $res);
check('desktop only: video style, mobile video + mobile poster cleared', ['video', [], []], [$f['heroStyle'] ?? null, $f['mobileVideo'] ?? null, $f['mobilePosterFrame'] ?? null]);
check('desktop only: desktop video + poster written, no warnings', [true, true, []], [is_array($f['desktopVideo'] ?? null) && count($f['desktopVideo']) === 1, is_array($f['desktopPosterFrame'] ?? null) && count($f['desktopPosterFrame']) === 1, $res['warnings']]);

// Mobile-poster-only: mobile = {asset: null, poster: X} — keyed on .asset, not mobile truthiness.
$videoImages->calls = [];
$res = $heroRes();
$f = $fieldsOf($mkVideoHero(['desktop' => $vShape('dclip'), 'mobile' => $vShape(null, 'mposter')]), $videoLayout, $res);
check('mobile poster only: mobile video [], mobile poster written, desktop poster []', [[702], [], [], [703]], $four($f));
check('mobile poster only: no warning (no mobile video was sent)', [], $res['warnings']);

// A successful video import's own item-level warning reaches the report.
$res = $heroRes();
$f = $fieldsOf($mkVideoHero(['desktop' => $vShape('healed'), 'mobile' => null]), $videoLayout, $res);
check('video import warning: style video and the item warning surfaced', ['video', ['Asset map entry for healed.mp4 was self-healed']], [$f['heroStyle'] ?? null, $res['warnings']]);

// Video hero with no other hero content: the resolved video is content, so style + fields are still written.
$res = $heroRes();
$f = $fieldsOf($mkVideoHero(['desktop' => $vShape('dclip'), 'mobile' => null], ['heading' => null, 'image' => null]), $videoLayout, $res);
check('video-only hero: heroStyle video written', 'video', $f['heroStyle'] ?? null);
$res = $heroRes();
check('control: same empty hero as textImage writes nothing (proves the video is what counts as content)', [], $fieldsOf($mkVideoHero([], ['heading' => null, 'image' => null, 'hero_style' => 'textImage', 'video' => null]), $videoLayout, $res));
check('video-only hero: desktopVideo written, others cleared', [true, [], [], []], [is_array($f['desktopVideo'] ?? null) && count($f['desktopVideo']) === 1, $f['mobileVideo'] ?? 'MISSING', $f['desktopPosterFrame'] ?? 'MISSING', $f['mobilePosterFrame'] ?? 'MISSING']);

// Desktop asset null → textImage, all four cleared, one warning; nothing downloaded for the video.
$videoImages->calls = [];
$res = $heroRes();
$f = $fieldsOf($mkVideoHero(['desktop' => $vShape(null, 'dposter'), 'mobile' => $vShape('mclip', 'mposter')]), $videoLayout, $res);
check('desktop null: textImage, all four cleared', ['textImage', [[], [], [], []]], [$f['heroStyle'] ?? null, $four($f)]);
check('desktop null: hero image still written, nothing else downloaded', [701, [['heroimg', null]]], [$f['desktopImage'][0] ?? null, $videoImages->calls]);
check('desktop null: one warning', ['Page "Home": hero style is Video but no Desktop Video file was supplied — the hero was imported as Text & Image.'], $res['warnings']);
$res = $heroRes();
$f = $fieldsOf($mkVideoHero([]), $videoLayout, $res);
check('empty video object: textImage + one warning', ['textImage', 1], [$f['heroStyle'] ?? null, count($res['warnings'])]);
$res = $heroRes();
$f = $fieldsOf($mkVideoHero([], ['video' => null]), $videoLayout, $res);
check('video null: textImage + one warning', ['textImage', 1], [$f['heroStyle'] ?? null, count($res['warnings'])]);

// Desktop oversize / failure → textImage, all four cleared, one warning; mobile never attempted.
$videoImages->calls = [];
$res = $heroRes();
$f = $fieldsOf($mkVideoHero(['desktop' => $vShape('big', 'dposter'), 'mobile' => $vShape('mclip', 'mposter')]), $videoLayout, $res);
check('desktop oversize: textImage, all four cleared', ['textImage', [[], [], [], []]], [$f['heroStyle'] ?? null, $four($f)]);
check('desktop oversize: mobile video and posters never downloaded', [['heroimg', null], ['big', 52428800]], $videoImages->calls);
check(
    'desktop oversize: one warning naming page, file and the cap',
    ['Page "Home": hero Desktop Video "big.mp4" could not be imported (the download failed, it is over the maxHeroVideoBytes limit (50 MiB), or the volume rejected the file type) — the hero was imported as Text & Image.'],
    $res['warnings'],
);
$sized = $mkVideoHero(['desktop' => $vShape('big')]);
$sized['fields']['video']['desktop']['asset']['size'] = 62914560;
$res = $heroRes();
$fieldsOf($sized, $videoLayout, $res);
check(
    'desktop oversize with known size: warning names the size',
    ['Page "Home": hero Desktop Video "big.mp4" could not be imported (it is 60 MiB, over the maxHeroVideoBytes limit of 50 MiB) — the hero was imported as Text & Image.'],
    $res['warnings'],
);

// Mobile failure with a mobile poster: video dropped (one warning), poster kept, still video style.
$videoImages->calls = [];
$res = $heroRes();
$f = $fieldsOf($mkVideoHero(['desktop' => $vShape('dclip', 'dposter'), 'mobile' => $vShape('fail', 'mposter')]), $videoLayout, $res);
check('mobile fail: still video style, mobile video [], posters kept', ['video', [702], [], [704], [705]], [$f['heroStyle'] ?? null, $f['desktopVideo'] ?? null, $f['mobileVideo'] ?? null, $f['desktopPosterFrame'] ?? null, $f['mobilePosterFrame'] ?? null]);
check(
    'mobile fail: one warning, about the video only',
    ['Page "Home": hero Mobile Video "fail.mp4" could not be imported (the download failed, it is over the maxHeroVideoBytes limit (50 MiB), or the volume rejected the file type) — it was dropped; the Desktop Video plays at every viewport.'],
    $res['warnings'],
);

// A failed poster → [] + warning, video style kept.
$res = $heroRes();
$f = $fieldsOf($mkVideoHero(['desktop' => $vShape('dclip', 'badposter')]), $videoLayout, $res);
check('poster fail: video style kept, poster [], one warning', ['video', [], 1], [$f['heroStyle'] ?? null, $f['desktopPosterFrame'] ?? null, count($res['warnings'])]);

// maxHeroVideoBytes override (per file) + non-positive falls back to 50 MiB.
$videoImages->calls = [];
$res = $heroRes();
$fieldsOf($mkVideoHero(['desktop' => $vShape('dclip'), 'mobile' => $vShape('mclip')]), $videoLayout, $res, ['maxHeroVideoBytes' => 1048576]);
check('config maxHeroVideoBytes applies to each video file', [1048576, 1048576], [$videoImages->calls[1][1] ?? null, $videoImages->calls[2][1] ?? null]);
foreach ([0, -5] as $badCap) {
    $videoImages->calls = [];
    $res = $heroRes();
    $fieldsOf($mkVideoHero(['desktop' => $vShape('dclip')]), $videoLayout, $res, ['maxHeroVideoBytes' => $badCap]);
    check("non-positive maxHeroVideoBytes ({$badCap}) falls back to 50 MiB", 52428800, $videoImages->calls[1][1] ?? null);
}

// Handle overrides via config.
$ovInner = new \craft\models\FieldLayout([
    'heroStyle' => new class {}, 'dv' => new class {}, 'mv' => new class {}, 'dp' => new class {}, 'mp' => new class {},
]);
$ovLayout = new \craft\models\FieldLayout(['hero' => new \craft\fields\ContentBlock($ovInner)]);
$res = $heroRes();
$f = $fieldsOf($mkVideoHero(['desktop' => $vShape('dclip', 'dposter'), 'mobile' => $vShape('mclip', 'mposter')]), $ovLayout, $res, [
    'heroDesktopVideoField' => 'dv', 'heroMobileVideoField' => 'mv', 'heroDesktopPosterField' => 'dp', 'heroMobilePosterField' => 'mp',
]);
check('handle overrides: all four written under the override handles', ['video', true], [$f['heroStyle'] ?? null, isset($f['dv'], $f['mv'], $f['dp'], $f['mp'])]);

// video + media_mode carousel → forced singleImage, carousel fields cleared, carousel items never downloaded.
$videoImages->calls = [];
$res = $heroRes();
$f = $fieldsOf($mkVideoHero(['desktop' => $vShape('dclip')], [
    'media_mode' => 'carousel', 'carousel_images' => [$mkItem('d1')], 'carousel_mobile_images' => [$mkItem('m1')],
]), $videoLayout, $res);
check('video + carousel: forced singleImage, carousel cleared', ['singleImage', [[], []]], [$f['heroMediaMode'] ?? null, [$f['heroCarouselDesktopImages'] ?? null, $f['heroCarouselMobileImages'] ?? null]]);
check('video + carousel: carousel items never downloaded, no warnings', [[['heroimg', null], ['dclip', 52428800]], []], [$videoImages->calls, $res['warnings']]);

// Layout without desktopVideo → textImage, nothing downloaded for video, one warning, no video keys.
$videoImages->calls = [];
$res = $heroRes();
$f = $fieldsOf($mkVideoHero(['desktop' => $vShape('dclip', 'dposter'), 'mobile' => $vShape('mclip')]), $noVideoLayout, $res);
check('no desktopVideo handle: textImage, no video keys', ['textImage', false], [$f['heroStyle'] ?? null, array_key_exists('desktopVideo', $f) || array_key_exists('mobileVideo', $f) || array_key_exists('desktopPosterFrame', $f)]);
check('no desktopVideo handle: only the hero image downloaded', [['heroimg', null]], $videoImages->calls);
check('no desktopVideo handle: one warning', ['Page "Home": hero style is Video but the hero field has no \'desktopVideo\' (or heroStyle) field (older starter, or the flat hero shape) — the hero was imported as Text & Image.'], $res['warnings']);

// Null layout (unknown = present): style and the video fields must agree.
$videoImages->calls = [];
$res = $heroRes();
$f = $fieldsOf($mkVideoHero(['desktop' => $vShape('dclip', 'dposter'), 'mobile' => $vShape('mclip', 'mposter')]), null, $res);
check('null layout: heroStyle video and all four fields written', ['video', [[702], [703], [704], [705]]], [$f['heroStyle'] ?? null, $four($f)]);
$res = $heroRes();
$f = $fieldsOf($mkVideoHero(['desktop' => $vShape(null)]), null, $res);
check('null layout, desktop null: textImage and all four fields cleared', ['textImage', [[], [], [], []]], [$f['heroStyle'] ?? null, $four($f)]);

// 1.4.0 payload (no video key, non-video style).
$videoImages->calls = [];
$old14 = $mkVideoHero([], ['hero_style' => 'textImage']);
unset($old14['fields']['video']);
$res = $heroRes();
$f = $fieldsOf($old14, $noVideoLayout, $res);
check('1.4.0 hero, layout without video fields: textImage, no video keys, no warnings', ['textImage', false, []], [$f['heroStyle'] ?? null, array_key_exists('desktopVideo', $f), $res['warnings']]);
check('1.4.0 hero: only the hero image downloaded', [['heroimg', null]], $videoImages->calls);
$res = $heroRes();
$f = $fieldsOf($old14, $videoLayout, $res);
check('1.4.0 hero on a video-capable layout: all four cleared, no warnings', [[[], [], [], []], []], [$four($f), $res['warnings']]);

// Dry run: style kept, nothing real downloaded, no warnings.
$res = $heroRes();
$f = $fieldsOf($mkVideoHero(['desktop' => $vShape('dclip', 'dposter'), 'mobile' => $vShape('mclip')]), $videoLayout, $res, [], true);
check('dry run: heroStyle video, no warnings', ['video', []], [$f['heroStyle'] ?? null, $res['warnings']]);


// Per-call cap is threaded importFromField → _importAsset → _download (not a global setter).
$imgSrc = file_get_contents(__DIR__ . '/../src/services/ImageImportService.php');
check('ImageImportService: importFromField accepts ?int $maxBytes', true, str_contains($imgSrc, 'function importFromField(?array $imageField, bool $dryRun = false, ?string $folderPathOverride = null, ?int $maxBytes = null, bool $keepInPlace = false)'));
check('ImageImportService: _download uses the override over the extension default', true, str_contains($imgSrc, '$maxBytes        = $maxBytesOverride ?? ($isVideo ? $this->_maxVideoBytes : self::MAX_IMAGE_BYTES);'));

\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = $fakePlugin;

// -----------------------------------------------------------------------------
echo "\nMatrixBuilder — page-level notes prepended to contentiqNotes\n";

$pageNotesOf = static fn(mixed $notes): mixed => callPrivate($importService, '_pageNotes', [['document' => ['notes' => $notes]]]);
check('_pageNotes: null → empty string', '', $pageNotesOf(null));
check('_pageNotes: whitespace-only → empty string', '', $pageNotesOf("  \n\t "));
check('_pageNotes: int → empty string', '', $pageNotesOf(123));
check('_pageNotes: array → empty string', '', $pageNotesOf([]));
check('_pageNotes: missing document → empty string', '', callPrivate($importService, '_pageNotes', [[]]));
check('_pageNotes: trims surrounding whitespace', 'Note', $pageNotesOf('  Note  '));

$noteBlocks = [
    ['type' => 'text', 'notes' => 'Block note.', 'fields' => []],
    ['type' => 'faq', 'notes' => '  ', 'fields' => []],
    ['type' => 'usp', 'notes' => 'Usp note.', 'fields' => []],
];
check(
    'blockNotes: page group first, then block groups',
    ["Page\nPage note.", "Text\nBlock note.", "USP\nUsp note."],
    callPrivate($importService, '_collectNoteLines', [['document' => ['notes' => ' Page note. ']], $noteBlocks]),
);
check(
    'blockNotes: unchanged when document.notes absent',
    ["Text\nBlock note.", "USP\nUsp note."],
    callPrivate($importService, '_collectNoteLines', [['document' => []], $noteBlocks]),
);
check(
    'blockNotes: page note alone',
    ["Page\nPage note."],
    callPrivate($importService, '_collectNoteLines', [['document' => ['notes' => 'Page note.']], []]),
);

// importPage() cannot run without live Craft (see the note above), so this is the
// smallest real composition: the payload's document.notes through ImportService's
// own _pageNotes() into MatrixBuilder::build(), exactly as importPage() wires it.
$e2ePayload = ['document' => ['slug' => 'x', 'notes' => 'Page note.'], 'blocks' => [
    ['type' => 'text', 'notes' => 'Block note.', 'fields' => ['columns' => 'singleColumn', 'nodes' => []]],
]];
$e2eBuilder = new \matrixcreate\contentiqimporter\services\MatrixBuilder();
$e2eBuilder->prepare(['blockOverrides' => []]);
$e2eBuilt = $e2eBuilder->build($e2ePayload['blocks'], false, 'x', [], callPrivate($importService, '_pageNotes', [$e2ePayload]));
check('payload → _pageNotes → build: contentiqNotes', "Page note.\n\nBlock note.", $e2eBuilt['matrixData']['new1']['fields']['contentiqNotes'] ?? null);

$notesBuilder = new \matrixcreate\contentiqimporter\services\MatrixBuilder();
$notesBuilder->prepare(['blockOverrides' => []]);
$notesBlock = static fn(?string $notes): array => ['type' => 'text', 'fields' => ['columns' => 'singleColumn', 'nodes' => []]] + ($notes === null ? [] : ['notes' => $notes]);

$b = $notesBuilder->build([$notesBlock('Block note.')], false, '', [], "  Page note.\n");
check('page + block notes: page first, blank line, block', "Page note.\n\nBlock note.", $b['matrixData']['new1']['fields']['contentiqNotes'] ?? null);
$b = $notesBuilder->build([$notesBlock(null)], false, '', [], 'Page note.');
check('page notes only: page note alone', 'Page note.', $b['matrixData']['new1']['fields']['contentiqNotes'] ?? null);
$b = $notesBuilder->build([$notesBlock('Block note.')]);
check('no page notes: block note exactly as before', 'Block note.', $b['matrixData']['new1']['fields']['contentiqNotes'] ?? null);
$b = $notesBuilder->build([$notesBlock(null)], false, '', [], '   ');
check('neither: field omitted', false, array_key_exists('contentiqNotes', $b['matrixData']['new1']['fields'] ?? []));

$tamBlock = static fn(string $n): array => ['type' => 'text_and_media', 'notes' => $n, 'fields' => []];
$b = $notesBuilder->build([$tamBlock('One.'), $tamBlock('Two.')], false, '', [], 'Page note.');
$groupedNotes = array_values(array_filter(array_map(static fn($e) => $e['fields']['contentiqNotes'] ?? null, $b['matrixData'])));
check('grouped blocks: joined block notes with page note prepended once', ["Page note.\n\nOne.\n\nTwo."], $groupedNotes);

// -----------------------------------------------------------------------------
echo "\nImportService — collection-child legacy-field clearing / Body-Text-content replacement (§7.6/§7.6.1, rulings O2/O4)\n";

$docWithH1 = [
    'type' => 'doc',
    'content' => [
        ['type' => 'heading', 'attrs' => ['level' => 1], 'content' => [['type' => 'text', 'text' => 'My Article Heading']]],
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Body copy.']]],
    ],
];

$docWithoutH1 = [
    'type' => 'doc',
    'content' => [
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Just a paragraph.']]],
    ],
];

$emptyBodyTextDoc = ['type' => 'doc', 'content' => []];

// (b) blocks present, no Body Text `content` (empty/absent) → contentField AND
// headingField are '' — explicitly present as empty strings, never omitted.
// This is also what an older ContentiQ deployment produces: blocks[] with no
// `content` key at all normalises to [] before this call.
$blocksPresentNoBodyText = callPrivate($importService, '_buildCollectionChildContentFields', [
    $emptyBodyTextDoc, true, 'articleContent', 'headline',
]);
check('blocks present, no Body Text content: contentField key exists', true, array_key_exists('articleContent', $blocksPresentNoBodyText));
check('blocks present, no Body Text content: contentField is empty string (not absent)', '', $blocksPresentNoBodyText['articleContent'] ?? 'MISSING');
check('blocks present, no Body Text content: headingField key exists', true, array_key_exists('headline', $blocksPresentNoBodyText));
check('blocks present, no Body Text content: headingField is empty string (not absent)', '', $blocksPresentNoBodyText['headline'] ?? 'MISSING');
check('blocks present, no Body Text content: exactly two keys written (no stray heading omission)', 2, count($blocksPresentNoBodyText));

// blocks present, no Body Text content, content_type has no headingField
// configured (e.g. blog_categories) → only contentField is cleared; there is
// no heading key to clear.
$blocksPresentNoBodyTextNoHeading = callPrivate($importService, '_buildCollectionChildContentFields', [
    [], true, 'body', null,
]);
check('blocks present, no Body Text content, no headingField configured: only contentField key written', ['body'], array_keys($blocksPresentNoBodyTextNoHeading));
check('blocks present, no Body Text content, no headingField configured: contentField is empty string', '', $blocksPresentNoBodyTextNoHeading['body'] ?? 'MISSING');

// (a) blocks present WITH non-empty Body Text `content` and no hero block →
// the first H1 is lifted into headingField and left out of contentField.
$blocksPresentWithBodyText = callPrivate($importService, '_buildCollectionChildContentFields', [
    $docWithH1, true, 'articleContent', 'headline',
]);
check(
    'blocks present + Body Text content, no hero: contentField renders the body with the H1 removed',
    '<p>Body copy.</p>',
    $blocksPresentWithBodyText['articleContent'] ?? null,
);
check('blocks present + Body Text content, no hero: headingField takes the H1', 'My Article Heading', $blocksPresentWithBodyText['headline'] ?? 'MISSING');
check('blocks present + Body Text content: exactly two keys written', 2, count($blocksPresentWithBodyText));

// blocks present + Body Text content, no headingField configured → only
// contentField, holding the rendered Body Text.
$blocksPresentWithBodyTextNoHeading = callPrivate($importService, '_buildCollectionChildContentFields', [
    $docWithoutH1, true, 'body', null,
]);
check('blocks present + Body Text content, no headingField configured: only contentField key written', ['body'], array_keys($blocksPresentWithBodyTextNoHeading));
check(
    'blocks present + Body Text content, no headingField configured: contentField renders the Body Text paragraph',
    '<p>Just a paragraph.</p>',
    $blocksPresentWithBodyTextNoHeading['body'] ?? null,
);

// Sorted by handle: the order the two fields are written in doesn't matter.
$childFields = static function(array $doc, ?string $heading, array $blockTypes) use ($importService): array {
    $fields = callPrivate($importService, '_buildCollectionChildContentFields', [
        $doc, true, 'articleContent', $heading, [], array_map(static fn(string $t): array => ['type' => $t], $blockTypes),
    ]);
    ksort($fields);

    return $fields;
};

check(
    'CTA block + Body Text with H1: heading lifted out of the body',
    ['articleContent' => '<p>Body copy.</p>', 'headline' => 'My Article Heading'],
    $childFields($docWithH1, 'headline', ['call_to_action']),
);
check(
    'hero among the blocks: headingField cleared, body unstripped',
    ['articleContent' => '<h1>My Article Heading</h1><p>Body copy.</p>', 'headline' => ''],
    $childFields($docWithH1, 'headline', ['call_to_action', 'hero']),
);
check(
    'blocks + Body Text without H1: headingField cleared',
    ['articleContent' => '<p>Just a paragraph.</p>', 'headline' => ''],
    $childFields($docWithoutH1, 'headline', ['call_to_action']),
);
check(
    'blocks + no Body Text: both cleared',
    ['articleContent' => '', 'headline' => ''],
    $childFields([], 'headline', ['call_to_action']),
);
check(
    'blocks, no headingField configured: H1 stays in the body',
    ['articleContent' => '<h1>My Article Heading</h1><p>Body copy.</p>'],
    $childFields($docWithH1, null, ['call_to_action']),
);
check(
    'blocks + Body Text that is only the H1: contentField written as empty string',
    ['articleContent' => '', 'headline' => 'My Article Heading'],
    $childFields(['type' => 'doc', 'content' => [$docWithH1['content'][0]]], 'headline', ['call_to_action']),
);

$noHeadingOnLayout = callPrivate($importService, '_buildCollectionChildContentFields', [
    $docWithH1, true, 'articleContent', 'headline', [], [['type' => 'call_to_action']], false,
]);
check(
    'blocks + headingField not on the layout: H1 stays in the body',
    '<h1>My Article Heading</h1><p>Body copy.</p>',
    $noHeadingOnLayout['articleContent'] ?? null,
);

// (c) blocks absent (pre-§7.1 behaviour, unchanged) → normal H1 extraction: the
// H1 is lifted into headingField and stripped from the body that renders
// into contentField (so it isn't rendered twice).
$blocksAbsentWithH1 = callPrivate($importService, '_buildCollectionChildContentFields', [
    $docWithH1, false, 'articleContent', 'headline',
]);
check('blocks absent + H1 present: headingField extracted', 'My Article Heading', $blocksAbsentWithH1['headline'] ?? null);
check('blocks absent + H1 present: contentField renders remaining body, H1 stripped', '<p>Body copy.</p>', $blocksAbsentWithH1['articleContent'] ?? null);

// blocks absent, no H1 in the doc → headingField is never populated (stays
// genuinely absent, not '') — this is the pre-existing behaviour and must
// stay untouched by the new blocks-present clearing path.
$blocksAbsentNoH1 = callPrivate($importService, '_buildCollectionChildContentFields', [
    $docWithoutH1, false, 'articleContent', 'headline',
]);
check('blocks absent, no H1: headingField key is genuinely absent (not cleared to \'\')', false, array_key_exists('headline', $blocksAbsentNoH1));
check('blocks absent, no H1: contentField renders the paragraph', '<p>Just a paragraph.</p>', $blocksAbsentNoH1['articleContent'] ?? null);

// blocks absent, no headingField configured → same as today: only contentField.
$blocksAbsentNoHeadingField = callPrivate($importService, '_buildCollectionChildContentFields', [
    $docWithoutH1, false, 'body', null,
]);
check('blocks absent, no headingField configured: only contentField key written', ['body'], array_keys($blocksAbsentNoHeadingField));

// -----------------------------------------------------------------------------
echo "\nImportService — §7.6.1 guard 2 / §7.7: 'previously non-empty' warnings\n";

check('empty string is not non-empty', false, callPrivate($importService, '_isFieldValueNonEmpty', ['']));
check('whitespace-only string is not non-empty', false, callPrivate($importService, '_isFieldValueNonEmpty', ["   \n\t"]));
check('empty tags-only HTML is not non-empty', false, callPrivate($importService, '_isFieldValueNonEmpty', ['<p></p>']));
check('null is not non-empty', false, callPrivate($importService, '_isFieldValueNonEmpty', [null]));
check('empty array is not non-empty', false, callPrivate($importService, '_isFieldValueNonEmpty', [[]]));
check('HTML with real text is non-empty', true, callPrivate($importService, '_isFieldValueNonEmpty', ['<p>Hello</p>']));
check('plain non-empty string is non-empty', true, callPrivate($importService, '_isFieldValueNonEmpty', ['Hello']));
check('non-empty array is non-empty', true, callPrivate($importService, '_isFieldValueNonEmpty', [[1, 2]]));

check(
    'nothing previously populated → no warnings',
    [],
    callPrivate($importService, '_buildBlockOwnershipWarnings', [false, false, 0, 'articleContent', 'headline', 'contentBlocks', false]),
);

$contentWarnings = callPrivate($importService, '_buildBlockOwnershipWarnings', [true, false, 0, 'articleContent', 'headline', 'contentBlocks', false]);
check('contentField previously non-empty, cleared (no Body Text content) → exactly one warning', 1, count($contentWarnings));
check(
    'contentField warning (cleared) names the handle and says "clearing"',
    "Blocks now own this page — clearing previously non-empty 'articleContent' field.",
    $contentWarnings[0] ?? null,
);

$contentReplacedWarnings = callPrivate($importService, '_buildBlockOwnershipWarnings', [true, false, 0, 'articleContent', 'headline', 'contentBlocks', true]);
check('contentField previously non-empty, replaced with Body Text content → exactly one warning', 1, count($contentReplacedWarnings));
check(
    'contentField warning (replaced with Body Text) names the handle and says "replacing", not "clearing"',
    "Blocks now own this page — replacing previously non-empty 'articleContent' field with Body Text content.",
    $contentReplacedWarnings[0] ?? null,
);

$headingWarnings = callPrivate($importService, '_buildBlockOwnershipWarnings', [false, true, 0, 'articleContent', 'headline', 'contentBlocks', false]);
check('headingField previously non-empty → exactly one warning', 1, count($headingWarnings));
check(
    'headingField warning names the handle',
    "Blocks now own this page's heading — clearing previously non-empty 'headline' field.",
    $headingWarnings[0] ?? null,
);

$headingReplaced = callPrivate($importService, '_buildBlockOwnershipWarnings', [false, true, 0, 'articleContent', 'headline', 'contentBlocks', true, 'Old', 'New']);
check(
    'new headline differs: warning says replacing, not clearing',
    ["Blocks now own this page — replacing previously non-empty 'headline' field with the Body Text heading."],
    $headingReplaced,
);
check(
    'new headline equals the old: no headingField warning',
    [],
    callPrivate($importService, '_buildBlockOwnershipWarnings', [false, true, 0, 'articleContent', 'headline', 'contentBlocks', true, 'Same', 'Same']),
);

$headingWarningsFor = static fn(mixed $old, string $new): array => callPrivate($importService, '_buildBlockOwnershipWarnings', [false, true, 0, 'articleContent', 'headline', 'contentBlocks', true, $old, $new]);
$richHeading = new class implements \Stringable {
    public function __toString(): string
    {
        return '<p>Fish &amp; Chips</p>';
    }
};
check('rich-text headline with the same words: no warning', [], $headingWarningsFor($richHeading, 'Fish & Chips'));
check('headline that can\'t be read as a string: says replacing, no error', 1, count($headingWarningsFor(new \stdClass(), 'New')));
check('unreadable value counts as non-empty, no error', true, callPrivate($importService, '_isFieldValueNonEmpty', [new \stdClass()]));

// With no new headline, the wording is unaffected by $contentReplacedWithBodyText.
$headingWarningsWithBodyText = callPrivate($importService, '_buildBlockOwnershipWarnings', [false, true, 0, 'articleContent', 'headline', 'contentBlocks', true]);
check('headingField warning wording unaffected by $contentReplacedWithBodyText', $headingWarnings, $headingWarningsWithBodyText);

$matrixWarnings = callPrivate($importService, '_buildBlockOwnershipWarnings', [false, false, 3, 'articleContent', 'headline', 'contentBlocks', false]);
check('matrix previously non-empty → exactly one warning', 1, count($matrixWarnings));
check(
    'matrix warning names the handle and count',
    "Content Blocks field 'contentBlocks' already holds 3 block(s) not written by this importer — this sync will replace them wholesale with new element IDs.",
    $matrixWarnings[0] ?? null,
);

$allThreeWarnings = callPrivate($importService, '_buildBlockOwnershipWarnings', [true, true, 1, 'articleContent', 'headline', 'contentBlocks', false]);
check('all three previously non-empty → three warnings', 3, count($allThreeWarnings));

// -----------------------------------------------------------------------------
// ImportService — CTA source routing (fields.source: 'page'|'global') and the
// footerCallToAction.showGlobalCallToAction lightswitch decision it drives.
//
// _ctaSource() is the pure classify-a-block-payload decision this feature is
// built on. _resolveCtaBlocks() itself needs a live Craft app for its
// per-block CTA-entry writes (same gap _resolveCtaEntry()/
// _resolveGlobalCtaEntry() already have — see PROGRESS.md), but its two
// early-return-null ("untouched") paths — dry run, no CTA blocks at all —
// never touch Craft and are covered directly below.
// _buildFooterGlobalCtaField() is the ContentBlock existence guard that
// mirrors _buildHeroInnerFields()'s heroStyle guard (the 1.22.0
// staging-field lesson — an unrecognised handle inside a ContentBlock's
// nested 'fields' array throws yii\base\UnknownPropertyException, uncaught
// by Craft's own save path); its $showGlobal parameter's ON/OFF ×
// field-present/field-missing matrix — including the OFF-side silent-skip
// asymmetry — is exercised in full below. All of it uses the same
// Reflection + craft-stubs approach as the hero-shape probe above.
// -----------------------------------------------------------------------------
echo "\nImportService — CTA source routing\n";

check(
    "absent fields.source → 'global' (ContentiQ's own default)",
    'global',
    callPrivate($importService, '_ctaSource', [['fields' => []]]),
);
check(
    "fields.source: 'global' → 'global'",
    'global',
    callPrivate($importService, '_ctaSource', [['fields' => ['source' => 'global']]]),
);
check(
    "fields.source: 'page' → 'page'",
    'page',
    callPrivate($importService, '_ctaSource', [['fields' => ['source' => 'page']]]),
);
check(
    "unrecognised fields.source value → 'global' (conservative default)",
    'global',
    callPrivate($importService, '_ctaSource', [['fields' => ['source' => 'bananas']]]),
);
check(
    "no 'fields' key at all → 'global'",
    'global',
    callPrivate($importService, '_ctaSource', [[]]),
);

// _resolveCtaBlocks()'s "untouched" (null) leg of the ON/OFF/untouched
// decision table — both callers already gate the whole CTA step behind
// !$dryRun, so the dry-run branch below is defensive only, but it's still
// pure enough to assert directly.
$ctaBlocksProbeResult = ['warnings' => []];
$untouchedMatrixData          = [];
$untouchedBlockKeyConsumption = [];
check(
    'dry run → untouched (null) regardless of ctaBlocks content',
    null,
    callPrivate($importService, '_resolveCtaBlocks', [
        &$untouchedMatrixData, &$untouchedBlockKeyConsumption, [['fields' => ['source' => 'page']]], &$ctaBlocksProbeResult, true, null,
    ]),
);
check(
    'no CTA blocks at all → untouched (null)',
    null,
    callPrivate($importService, '_resolveCtaBlocks', [
        &$untouchedMatrixData, &$untouchedBlockKeyConsumption, [], &$ctaBlocksProbeResult, false, null,
    ]),
);

// _buildFooterGlobalCtaField() guard — config carries the (default) handles;
// takes $config as a parameter rather than calling _getConfig() itself
// specifically so it's testable here without a Craft::$app bootstrap. The
// same three layout shapes are probed under both $showGlobal intents, since
// the warn-vs-silent behaviour on a miss is the part that differs by intent.
$footerCtaConfig = [
    'footerCtaField'           => 'footerCallToAction',
    'footerCtaShowGlobalField' => 'showGlobalCallToAction',
];

// --- ON ($showGlobal = true) — a miss is worth a per-page warning.
$footerResultA = ['warnings' => []];
check(
    'ON + null owner field layout → nothing written',
    null,
    callPrivate($importService, '_buildFooterGlobalCtaField', [null, $footerCtaConfig, &$footerResultA, true]),
);
check('ON + null owner field layout → one warning', 1, count($footerResultA['warnings']));

// Outer 'footerCallToAction' present but not a ContentBlock field (e.g. an
// older/flat-shape fork) — same "skip, don't crash" outcome as a missing field.
$footerResultB = ['warnings' => []];
$notAContentBlockLayout = new \craft\models\FieldLayout(['footerCallToAction' => new class {}]);
check(
    "ON + 'footerCallToAction' not a ContentBlock instance → nothing written",
    null,
    callPrivate($importService, '_buildFooterGlobalCtaField', [$notAContentBlockLayout, $footerCtaConfig, &$footerResultB, true]),
);
check("ON + 'footerCallToAction' not a ContentBlock instance → one warning", 1, count($footerResultB['warnings']));

// Outer field is a ContentBlock, but its OWN nested layout predates
// 'showGlobalCallToAction' — the load-bearing guard this whole method exists
// for (writing the handle anyway would throw UnknownPropertyException).
$footerResultC = ['warnings' => []];
$innerLayoutNoHandle = new \craft\models\FieldLayout([]);
$layoutMissingInnerHandle = new \craft\models\FieldLayout([
    'footerCallToAction' => new \craft\fields\ContentBlock($innerLayoutNoHandle),
]);
check(
    "ON + ContentBlock present but missing 'showGlobalCallToAction' inner handle → nothing written",
    null,
    callPrivate($importService, '_buildFooterGlobalCtaField', [$layoutMissingInnerHandle, $footerCtaConfig, &$footerResultC, true]),
);
check("ON + missing inner handle → one warning naming it", true, str_contains($footerResultC['warnings'][0] ?? '', 'showGlobalCallToAction'));

// Both layers present (current Craft Starter shape) — the lightswitch value
// is returned, nested under the ContentBlock's own 'fields' shape, no warning.
$footerResultD = ['warnings' => []];
$innerLayoutWithHandle = new \craft\models\FieldLayout(['showGlobalCallToAction' => new class {}]);
$layoutWithInnerHandle = new \craft\models\FieldLayout([
    'footerCallToAction' => new \craft\fields\ContentBlock($innerLayoutWithHandle),
]);
$footerFieldValuesOn = callPrivate($importService, '_buildFooterGlobalCtaField', [$layoutWithInnerHandle, $footerCtaConfig, &$footerResultD, true]);
check(
    'ON + both layers present → showGlobalCallToAction: true nested under footerCallToAction.fields',
    true,
    ($footerFieldValuesOn['footerCallToAction']['fields']['showGlobalCallToAction'] ?? null) === true,
);
check('ON + both layers present → no warning', [], $footerResultD['warnings']);

// --- OFF ($showGlobal = false) — the new page-source-CTA-only decision. Same
// layout-guard logic, but a miss is SILENT: there's nothing to disable, and
// collection children (case studies/team) routinely carry 'page'-source CTA
// blocks with no footerCallToAction field at all — warning on every one of
// them would be spam, not signal.
$footerResultE = ['warnings' => []];
check(
    'OFF + null owner field layout → nothing written',
    null,
    callPrivate($importService, '_buildFooterGlobalCtaField', [null, $footerCtaConfig, &$footerResultE, false]),
);
check('OFF + null owner field layout → SILENT, no warning', [], $footerResultE['warnings']);

$footerResultF = ['warnings' => []];
check(
    "OFF + 'footerCallToAction' not a ContentBlock instance → nothing written",
    null,
    callPrivate($importService, '_buildFooterGlobalCtaField', [$notAContentBlockLayout, $footerCtaConfig, &$footerResultF, false]),
);
check("OFF + 'footerCallToAction' not a ContentBlock instance → SILENT, no warning", [], $footerResultF['warnings']);

$footerResultG = ['warnings' => []];
check(
    "OFF + ContentBlock present but missing 'showGlobalCallToAction' inner handle → nothing written",
    null,
    callPrivate($importService, '_buildFooterGlobalCtaField', [$layoutMissingInnerHandle, $footerCtaConfig, &$footerResultG, false]),
);
check('OFF + missing inner handle → SILENT, no warning', [], $footerResultG['warnings']);

// Both layers present, OFF — the lightswitch value written is false (not
// simply omitted), still with no warning (there's a field, and it wrote fine).
$footerResultH = ['warnings' => []];
$footerFieldValuesOff = callPrivate($importService, '_buildFooterGlobalCtaField', [$layoutWithInnerHandle, $footerCtaConfig, &$footerResultH, false]);
check(
    'OFF + both layers present → showGlobalCallToAction: false nested under footerCallToAction.fields',
    true,
    ($footerFieldValuesOff['footerCallToAction']['fields']['showGlobalCallToAction'] ?? null) === false,
);
check('OFF + both layers present → no warning', [], $footerResultH['warnings']);

// -----------------------------------------------------------------------------
// ImportService::_importPageAssets() — assets[]/files[] routing and tallying
// (1.25.0). ContentiQ's wire contract already separates images (`assets[]`,
// each item now also carrying `mime`) from non-images (`files[]`) — routing
// to ImageImportService::importFromField() vs ::importFile() is decided by
// which array an item came from, NOT by inspecting its `mime` (the array
// split IS the mime routing — see docs/assets.md). Verified here against a
// recording ImageImportService double (swapped into ContentIQImporter::$plugin
// and restored afterwards, so the CTA/hero sections above/below keep using
// their own $fakeImages/$fakePlugin), asserting the right method is called
// for each array and that _tallyAssetResult()'s created/reused/relocated
// counts land correctly off controlled return values.
// -----------------------------------------------------------------------------
echo "\nImportService — page assets[]/files[] routing (1.25.0)\n";

$previousPlugin = \matrixcreate\contentiqimporter\ContentIQImporter::$plugin;

$recordingImages = new class {
    public array $calls = [];

    public function claimFailureReport(array $file): bool { return true; }
    public function forgetFailureReports(): void {}
    public function importFromField($item, $dryRun = false, $folderPathOverride = null)
    {
        $this->calls[] = ['method' => 'importFromField', 'item' => $item, 'folder' => $folderPathOverride];

        // A fresh download — created, never reused/relocated.
        return ['id' => 1, 'filename' => $item['filename'] ?? 'a.jpg', 'reused' => false, 'relocated' => false];
    }

    public function importFile($item, $dryRun = false, $folderPathOverride = null)
    {
        $this->calls[] = ['method' => 'importFile', 'item' => $item, 'folder' => $folderPathOverride];

        // A reused-and-relocated legacy-folder hit.
        return ['id' => 2, 'filename' => $item['filename'] ?? 'b.pdf', 'reused' => true, 'relocated' => true];
    }
};

$recordingPlugin = new class {
    public $images;
};
$recordingPlugin->images = $recordingImages;
\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = $recordingPlugin;

// Neither item carries a `folder` — a non-null one would route
// _importPageAssets() through AssetFolderPath::withSubfolder()'s DEFAULT
// (real) sanitizer, which calls craft\helpers\Assets::prepareAssetName() —
// unavailable in this Craft-free harness (see the AssetFolderPath section
// above; the flat-vs-sitemap folder-override test further down loads a
// stand-in for that one real call). The per-item folder-nesting behaviour
// itself is already covered there via the injectable $sanitizer; this
// section is scoped to the array-origin routing decision. _importPageAssets()
// now takes _preparePageAssetTargets()'s return shape, constructed by hand
// here rather than resolved for real (that needs a live Craft volume).
$pageAssetsData = [
    'assets' => [
        ['key' => 'k1', 'url' => 'https://example.com/a.jpg', 'filename' => 'a.jpg', 'mime' => 'image/jpeg', 'folder' => null],
    ],
    'files' => [
        ['key' => 'k2', 'url' => 'https://example.com/b.pdf', 'filename' => 'b.pdf', 'mime' => 'application/pdf', 'folder' => null],
    ],
];
$routingTargets = ['pageFolder' => 'contentiq/homepage', 'isSitemap' => false, 'documentsReady' => true, 'warnings' => []];

$pageAssetsResult = callPrivate($importService, '_importPageAssets', [$pageAssetsData, $routingTargets, false]);

check('assets[] item (mime image/jpeg) routes through importFromField', 'importFromField', $recordingImages->calls[0]['method'] ?? null);
check('files[] item (mime application/pdf) routes through importFile', 'importFile', $recordingImages->calls[1]['method'] ?? null);
check('assets[] item with no folder gets no folderPathOverride', null, $recordingImages->calls[0]['folder']);
check('files[] item with no folder gets no folderPathOverride', null, $recordingImages->calls[1]['folder']);
check('pageAssets tallies the fresh download as created', ['created' => 1, 'reused' => 0, 'relocated' => 0, 'failed' => 0], $pageAssetsResult['pageAssets']);
check('pageFiles tallies the reused+relocated hit correctly', ['created' => 0, 'reused' => 1, 'relocated' => 1, 'failed' => 0], $pageAssetsResult['pageFiles']);
check('no warnings for two well-formed items', [], $pageAssetsResult['warnings']);

// -----------------------------------------------------------------------------
// Per-item `folder` sub-level is gated on strategy — a non-null `folder` on
// an assets[]/files[] item must be IGNORED under 'flat' (byte-identical
// promise: no client site gets a surprise subfolder just from upgrading) and
// APPLIED under 'sitemap'. The 'sitemap' case exercises
// AssetFolderPath::withSubfolder()'s real (non-injected) sanitizer, so it
// needs the stand-in craft\helpers\Assets loaded first.
// -----------------------------------------------------------------------------
echo "\nImportService — per-item folder override gated on assetFolderStrategy\n";

$folderItemData = [
    'assets' => [
        ['key' => 'k5', 'url' => 'https://example.com/e.jpg', 'filename' => 'e.jpg', 'folder' => 'Product Grid'],
    ],
    'files' => [],
];

$recordingImages->calls = [];
$flatTargets = ['pageFolder' => 'contentiq', 'isSitemap' => false, 'documentsReady' => true, 'warnings' => []];
callPrivate($importService, '_importPageAssets', [$folderItemData, $flatTargets, false]);
check(
    "'flat' strategy: item's own folder is ignored — no folderPathOverride",
    null,
    $recordingImages->calls[0]['folder'],
);

require_once __DIR__ . '/fixtures/assets-helper-stub.php';

$recordingImages->calls = [];
$sitemapTargets = ['pageFolder' => 'contentiq/homepage', 'isSitemap' => true, 'documentsReady' => true, 'warnings' => []];
callPrivate($importService, '_importPageAssets', [$folderItemData, $sitemapTargets, false]);
check(
    "'sitemap' strategy: item's own folder DOES produce a folderPathOverride",
    'contentiq/homepage/product-grid',
    $recordingImages->calls[0]['folder'],
);

// -----------------------------------------------------------------------------
// R9 (Image Gallery folder mode, docs/assets.md, plan §4b) —
// _resolveProtectedGalleryFolderIds() computes the per-page "protected
// folder" set passed to ImageImportService::setProtectedFolderIds() before
// MatrixBuilder::build() (see ImportService's call sites in importPage()/
// _importCollectionChild()) so a block image (hero/card/text_and_media)
// already sitting in a folder-mode gallery's folder is never relocated out
// of it. Exercised directly via reflection: no-op under 'flat', ignores
// non-gallery/images-mode blocks, resolves a folder-mode gallery's folder
// name to its Craft folder id (via the real, non-injected
// AssetFolderPath::withSubfolder() sanitizer — assets-helper-stub already
// loaded above), de-duplicates when two galleries share a folder, and
// treats an unresolvable folder (e.g. a dry run, before anything's synced)
// as simply nothing to protect, not an error.
// -----------------------------------------------------------------------------
echo "\nImportService — R9 protected-folder-set (Image Gallery folder mode)\n";

$protectedFolderImages = new class {
    public array $resolveCalls = [];
    /** @var array<string, int> path => folder id */
    public array $folderIdsByPath = [];

    public function resolveFolderByPath(string $path, bool $dryRun)
    {
        $this->resolveCalls[] = $path;

        if (!isset($this->folderIdsByPath[$path])) {
            return null;
        }

        $id = $this->folderIdsByPath[$path];

        return new class($id) {
            public function __construct(public int $id)
            {
            }
        };
    }
};

$protectedFolderPlugin = new class {
    public $images;
};
$protectedFolderPlugin->images = $protectedFolderImages;
\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = $protectedFolderPlugin;

$galleryFolderBlock      = ['type' => 'image_gallery', 'fields' => ['source' => 'folder', 'folder' => 'Product Category Grid']];
$galleryImagesModeBlock  = ['type' => 'image_gallery', 'fields' => ['source' => 'images', 'folder' => null]];
$textBlockForProtection  = ['type' => 'text', 'fields' => ['columns' => 'singleColumn']];

check(
    "'flat' strategy: always empty, regardless of blocks — folder mode doesn't resolve there",
    [],
    callPrivate($importService, '_resolveProtectedGalleryFolderIds', [[$galleryFolderBlock], 'contentiq/homepage', false, false]),
);

check(
    "'sitemap' strategy, no image_gallery blocks: empty",
    [],
    callPrivate($importService, '_resolveProtectedGalleryFolderIds', [[$textBlockForProtection], 'contentiq/homepage', true, false]),
);

check(
    "'sitemap' strategy, images-mode gallery: empty — 'folder' key is ignored outside folder mode",
    [],
    callPrivate($importService, '_resolveProtectedGalleryFolderIds', [[$galleryImagesModeBlock], 'contentiq/homepage', true, false]),
);

$protectedFolderImages->folderIdsByPath = ['contentiq/homepage/product-category-grid' => 42];
check(
    "'sitemap' strategy, folder-mode gallery: resolves to the gallery folder's id",
    [42],
    callPrivate($importService, '_resolveProtectedGalleryFolderIds', [[$galleryFolderBlock], 'contentiq/homepage', true, false]),
);

check(
    'two galleries sharing the same resolved folder: de-duplicated',
    [42],
    callPrivate($importService, '_resolveProtectedGalleryFolderIds', [[$galleryFolderBlock, $galleryFolderBlock], 'contentiq/homepage', true, false]),
);

$protectedFolderImages->folderIdsByPath = []; // not-yet-existing, e.g. a dry run before anything's synced
check(
    'unresolvable folder (e.g. dry-run not-yet-existing): contributes nothing, not an error',
    [],
    callPrivate($importService, '_resolveProtectedGalleryFolderIds', [[$galleryFolderBlock], 'contentiq/homepage', true, true]),
);

// -----------------------------------------------------------------------------
// A missing/misconfigured documentVolume must not fail the whole page — only
// files[] is skipped (with a page-level warning); assets[] still imports.
// Exercises _preparePageAssetTargets() directly (not just _importPageAssets()),
// since that's where prepareDocuments()'s exception is caught.
// -----------------------------------------------------------------------------
echo "\nImportService — missing documentVolume degrades gracefully (does not fail the page)\n";

$missingDocsImages = new class {
    public array $importFromFieldCalls = [];

    public function setAllowPrivateAssetUrls($allow)
    {
    }

    public function setMaxVideoBytes($bytes)
    {
    }

    public function prepare($volumeHandle, $folderPath, $dryRun = false, $relocate = false, $legacyFolderPath = null)
    {
    }

    public function prepareDocuments($volumeHandle, $folderPath, $dryRun = false, $relocate = false, $legacyFolderPath = null)
    {
        throw new \Exception("Asset volume '{$volumeHandle}' not found. Check the 'documentVolume' key in config/contentiq.php.");
    }

    public function claimFailureReport(array $file): bool { return true; }
    public function forgetFailureReports(): void {}
    public function importFromField($item, $dryRun = false, $folderPathOverride = null)
    {
        $this->importFromFieldCalls[] = $item;

        return ['id' => 1, 'filename' => $item['filename'] ?? 'x', 'reused' => false, 'relocated' => false];
    }

    public function importFile($item, $dryRun = false, $folderPathOverride = null)
    {
        // Must never be reached — files[] is skipped entirely when
        // prepareDocuments() failed. A call here fails this test loudly
        // (uncaught exception) rather than silently mis-tallying.
        throw new \Exception('importFile() must not be called when documentsReady is false.');
    }
};

$missingDocsPlugin = new class {
    public $images;
};
$missingDocsPlugin->images = $missingDocsImages;
\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = $missingDocsPlugin;

$configMissingDocs = [
    'assetVolume'         => 'images',
    'assetFolder'         => 'contentiq',
    'assetFolderStrategy' => 'flat',
    'documentVolume'      => 'documents',
];
$dataMissingDocs = [
    'document' => ['path' => []],
    'assets'   => [
        ['key' => 'a1', 'url' => 'https://example.com/a1.jpg', 'filename' => 'a1.jpg'],
    ],
    'files' => [
        ['key' => 'f1', 'url' => 'https://example.com/f1.pdf', 'filename' => 'f1.pdf'],
        ['key' => 'f2', 'url' => 'https://example.com/f2.pdf', 'filename' => 'f2.pdf'],
    ],
];

$targetsMissingDocs = callPrivate($importService, '_preparePageAssetTargets', [$dataMissingDocs, $configMissingDocs, false]);

check('missing documentVolume: documentsReady is false', false, $targetsMissingDocs['documentsReady']);
check(
    'missing documentVolume: page-level warning names the volume and file count',
    "Documents volume 'documents' not found — 2 file(s) skipped. Check the 'documentVolume' key in config/contentiq.php.",
    $targetsMissingDocs['warnings'][0] ?? null,
);

$resultMissingDocs = callPrivate($importService, '_importPageAssets', [$dataMissingDocs, $targetsMissingDocs, false]);

check('missing documentVolume: assets[] still imports normally (1 created)', ['created' => 1, 'reused' => 0, 'relocated' => 0, 'failed' => 0], $resultMissingDocs['pageAssets']);
check('missing documentVolume: pageFiles stays zeroed — files[] skipped', ['created' => 0, 'reused' => 0, 'relocated' => 0, 'failed' => 0], $resultMissingDocs['pageFiles']);
check(
    'missing documentVolume: the warning survives into _importPageAssets()\'s result',
    true,
    in_array("Documents volume 'documents' not found — 2 file(s) skipped. Check the 'documentVolume' key in config/contentiq.php.", $resultMissingDocs['warnings'], true),
);

\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = $previousPlugin;

// -----------------------------------------------------------------------------
// ImageImportService — filename-match collision avoidance (real-data bug):
// a Step B (or 'sitemap' legacy-fallback) filename match must be reused
// ONLY when it isn't already claimed by a DIFFERENT ContentIQ key. Without
// this, two independent ContentiQ assets sharing a filename (every page
// having its own "hero.jpg" is the common shape ContentiQ actually sends)
// collapsed onto one Craft element — each successive page's Step B reuse
// (and, under 'sitemap', its relocation) stole the element out from under
// every earlier page, silently emptying their own folders.
//
// _shouldReuseFilenameMatch() is the pure decision behind BOTH Step B call
// sites in ImageImportService::_importAsset() (the expected-folder lookup
// and the legacy-folder fallback — see the "both call sites share this one
// method" check below), factored out specifically because the DB lookup
// that feeds it (_isClaimedByKeyMapping(), craft\db\Query against
// contentiq_asset_syncs) needs a live Craft install this Craft-free harness
// doesn't have (see AGENTS.md's testing section) — so (a)/(b)/(c) below
// cover the decision itself, not the SQL behind it.
// -----------------------------------------------------------------------------
echo "\nImageImportService — filename-match collision avoidance (Step B + legacy fallback)\n";

require __DIR__ . '/../src/services/ImageImportService.php';

$imageImportService = new \matrixcreate\contentiqimporter\services\ImageImportService();

check(
    '(a) filename match on an element mapped to another key → NOT reused (falls through to the download path)',
    false,
    callPrivate($imageImportService, '_shouldReuseFilenameMatch', [true]),
);
check(
    '(b) filename match on an unmapped (unclaimed) element → reused',
    true,
    callPrivate($imageImportService, '_shouldReuseFilenameMatch', [false]),
);

$imageImportServiceSource = file_get_contents(__DIR__ . '/../src/services/ImageImportService.php');
check(
    '(c) the legacy-folder fallback shares the SAME guard as the expected-folder Step B lookup — exactly 2 call sites, not a diverged/duplicated copy',
    2,
    substr_count($imageImportServiceSource, '$this->_shouldReuseFilenameMatch('),
);

// -----------------------------------------------------------------------------
// ImageImportService — Step A self-heal for a mapping shared by several keys
// (real AA data: element 25's "HeroImage.jpg" was mapped by ~62 different
// keys — every page's own hero image, collapsed onto one element by the
// pre-fix Step B bug). Step A now treats the OLDEST contentiq_asset_syncs
// row (lowest id) sharing an element as the rightful owner; every other
// key's row is dropped and re-resolves as its own asset.
//
// _isOldestMappingOwner() is the pure decision — factored out for the same
// reason as _shouldReuseFilenameMatch() above: the DB query that gathers
// the sibling row ids (craft\db\Query against contentiq_asset_syncs) needs
// a live Craft install this harness doesn't have. NOT covered here (and
// not executable in this harness at all): the actual DELETE + fall-through
// to Step B/download inside _importAsset()'s Step A block, the page-level
// "shared a Craft asset with N other ContentiQ keys" warning text
// end-to-end, and relocation running only for the surviving owner — all of
// that needs Asset::find()/a live contentiq_asset_syncs table to exercise
// for real; verified by code review instead (see docs/assets.md's Step A
// self-heal paragraph for the reasoning this pure decision implements).
// -----------------------------------------------------------------------------
echo "\nImageImportService — Step A self-heal: oldest-mapping-row ownership\n";

check(
    'owner keeps: current row IS the oldest (lowest id) among all rows sharing the element',
    true,
    callPrivate($imageImportService, '_isOldestMappingOwner', [5, [5, 10, 20]]),
);
check(
    'non-owner drops: current row is NOT the oldest — a different (lower-id) row owns the element',
    false,
    callPrivate($imageImportService, '_isOldestMappingOwner', [10, [5, 10, 20]]),
);
check(
    'non-owner drops regardless of list order — order of $allRowIdsForElement must not matter',
    false,
    callPrivate($imageImportService, '_isOldestMappingOwner', [20, [20, 5, 10]]),
);
check(
    'a row with no siblings (itself only) is trivially the owner',
    true,
    callPrivate($imageImportService, '_isOldestMappingOwner', [7, [7]]),
);
check(
    'defensive default: an empty sibling list (should never happen — caller always includes the row itself) is treated as owner',
    true,
    callPrivate($imageImportService, '_isOldestMappingOwner', [7, []]),
);

// -----------------------------------------------------------------------------
// NodesRenderer — blockquote support (Gap 1: flat nodes[] shape; Gap 2: raw
// ProseMirror content shape). NodesRenderer/UrlSafety are already required
// above for the MatrixBuilder section.
// -----------------------------------------------------------------------------
echo "\nNodesRenderer — blockquote\n";

$nodesRenderer = new \matrixcreate\contentiqimporter\services\NodesRenderer();

// Gap 1: flat node (nodes[] blocks path) — text only, no content array.
check(
    'flat blockquote: text only',
    '<blockquote><p>Just a quote.</p></blockquote>',
    $nodesRenderer->render([
        ['type' => 'blockquote', 'text' => 'Just a quote.'],
    ]),
);

// Gap 1: flat node with content carrying a hardBreak and a mark.
check(
    'flat blockquote: content with hardBreak + mark',
    '<blockquote><p><strong>First line.</strong><br>Second line.</p></blockquote>',
    $nodesRenderer->render([
        [
            'type'    => 'blockquote',
            'text'    => "First line.\nSecond line.",
            'content' => [
                ['type' => 'text', 'text' => 'First line.', 'marks' => [['type' => 'bold']]],
                ['type' => 'hardBreak'],
                ['type' => 'text', 'text' => 'Second line.'],
            ],
        ],
    ]),
);

// Gap 1: empty flat node → nothing rendered.
check(
    'flat blockquote: empty → empty string',
    '',
    $nodesRenderer->render([
        ['type' => 'blockquote', 'text' => ''],
    ]),
);

// Gap 2: raw ProseMirror content path — nested blockquote wrapping one paragraph.
check(
    'nested blockquote: one paragraph',
    '<blockquote><p>Quoted line.</p></blockquote>',
    $nodesRenderer->renderDocument([
        [
            'type'    => 'blockquote',
            'content' => [
                ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Quoted line.']]],
            ],
        ],
    ]),
);

// Gap 2: nested blockquote wrapping two paragraphs — each keeps its own <p>.
check(
    'nested blockquote: two paragraphs',
    '<blockquote><p>First para.</p><p>Second para.</p></blockquote>',
    $nodesRenderer->renderDocument([
        [
            'type'    => 'blockquote',
            'content' => [
                ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'First para.']]],
                ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Second para.']]],
            ],
        ],
    ]),
);

// Gap 2: empty nested blockquote → nothing rendered.
check(
    'nested blockquote: empty → empty string',
    '',
    $nodesRenderer->renderDocument([
        ['type' => 'blockquote', 'content' => []],
    ]),
);

// -----------------------------------------------------------------------------
// NodesRenderer — 'smaller' mark renders as <span class="smaller"> for
// CKEditor Styles (raw ProseMirror content path, same as other inline marks).
// -----------------------------------------------------------------------------
echo "\nNodesRenderer — smaller mark\n";

check(
    'heading: trailing run carries the smaller mark',
    '<h1>Shop for hammers <span class="smaller">in Kent</span></h1>',
    $nodesRenderer->renderDocument([
        [
            'type'    => 'heading',
            'attrs'   => ['level' => 1],
            'content' => [
                ['type' => 'text', 'text' => 'Shop for hammers '],
                ['type' => 'text', 'text' => 'in Kent', 'marks' => [['type' => 'smaller']]],
            ],
        ],
    ]),
);

check(
    'heading: smaller stacked with bold wraps both tags',
    '<h1>Shop for hammers <strong><span class="smaller">in Kent</span></strong></h1>',
    $nodesRenderer->renderDocument([
        [
            'type'    => 'heading',
            'attrs'   => ['level' => 1],
            'content' => [
                ['type' => 'text', 'text' => 'Shop for hammers '],
                ['type' => 'text', 'text' => 'in Kent', 'marks' => [['type' => 'bold'], ['type' => 'smaller']]],
            ],
        ],
    ]),
);

// -----------------------------------------------------------------------------
// Eyebrow (schema 1.8.0): inline 'eyebrow' mark -> <span class="eyebrows">
// (the starter's CKEditor "Eyebrows" style; note the plural class), and the
// hero payload's plain-text `eyebrow` key -> a paragraph directly above the
// heading, in the heading's own field.
// -----------------------------------------------------------------------------
echo "\nNodesRenderer — eyebrow mark\n";

check(
    'paragraph: whole run carries the eyebrow mark',
    '<p><span class="eyebrows">Our services</span></p>',
    $nodesRenderer->renderDocument([
        [
            'type'    => 'paragraph',
            'content' => [
                ['type' => 'text', 'text' => 'Our services', 'marks' => [['type' => 'eyebrow']]],
            ],
        ],
    ]),
);

check(
    'paragraph: eyebrow on every run gives ONE outer span, bold inside',
    '<p><span class="eyebrows">Our <strong>best</strong> work</span></p>',
    $nodesRenderer->renderDocument([
        [
            'type'    => 'paragraph',
            'content' => [
                ['type' => 'text', 'text' => 'Our ', 'marks' => [['type' => 'eyebrow']]],
                ['type' => 'text', 'text' => 'best', 'marks' => [['type' => 'bold'], ['type' => 'eyebrow']]],
                ['type' => 'text', 'text' => ' work', 'marks' => [['type' => 'eyebrow']]],
            ],
        ],
    ]),
);

check(
    'paragraph: eyebrow with a link inside sits in the single span',
    '<p><span class="eyebrows">See <a href="https://example.com/x">our work</a></span></p>',
    $nodesRenderer->renderDocument([
        [
            'type'    => 'paragraph',
            'content' => [
                ['type' => 'text', 'text' => 'See ', 'marks' => [['type' => 'eyebrow']]],
                ['type' => 'text', 'text' => 'our work', 'marks' => [['type' => 'eyebrow'], ['type' => 'link', 'attrs' => ['href' => 'https://example.com/x']]]],
            ],
        ],
    ]),
);

check(
    'paragraph: eyebrow on only SOME runs falls back to per-run wrapping',
    '<p><span class="eyebrows">Our </span>work</p>',
    $nodesRenderer->renderDocument([
        [
            'type'    => 'paragraph',
            'content' => [
                ['type' => 'text', 'text' => 'Our ', 'marks' => [['type' => 'eyebrow']]],
                ['type' => 'text', 'text' => 'work'],
            ],
        ],
    ]),
);

echo "\nNodesRenderer::render() — eyebrow paragraphs (page text / body-text blocks)\n";

$eb = ['type' => 'eyebrow'];
check(
    'render(): eyebrow + bold gives ONE outer span',
    '<p><span class="eyebrows">Our <strong>best</strong> work</span></p>',
    $nodesRenderer->render([[
        'type'    => 'paragraph',
        'content' => [
            ['type' => 'text', 'text' => 'Our ', 'marks' => [$eb]],
            ['type' => 'text', 'text' => 'best', 'marks' => [['type' => 'bold'], $eb]],
            ['type' => 'text', 'text' => ' work', 'marks' => [$eb]],
        ],
    ]]),
);
check(
    'render(): eyebrow + link sits in the single span',
    '<p><span class="eyebrows">See <a href="https://example.com/x">our work</a></span></p>',
    $nodesRenderer->render([[
        'type'    => 'paragraph',
        'content' => [
            ['type' => 'text', 'text' => 'See ', 'marks' => [$eb]],
            ['type' => 'text', 'text' => 'our work', 'marks' => [$eb, ['type' => 'link', 'attrs' => ['href' => 'https://example.com/x']]]],
        ],
    ]]),
);
check(
    'render(): partial eyebrow coverage falls back to per-run wrapping',
    '<p><span class="eyebrows">Our </span>work</p>',
    $nodesRenderer->render([[
        'type'    => 'paragraph',
        'content' => [
            ['type' => 'text', 'text' => 'Our ', 'marks' => [$eb]],
            ['type' => 'text', 'text' => 'work'],
        ],
    ]]),
);

foreach (['renderDocument' => 'renderDocument()', 'render' => 'render()'] as $method => $label) {
    check(
        "{$label}: mid-line hardBreak stays inside the single eyebrow span",
        '<p><span class="eyebrows">Line one<br>Line two</span></p>',
        $nodesRenderer->{$method}([[
            'type'    => 'paragraph',
            'content' => [
                ['type' => 'text', 'text' => 'Line one', 'marks' => [$eb]],
                ['type' => 'hardBreak'],
                ['type' => 'text', 'text' => 'Line two', 'marks' => [$eb]],
            ],
        ]]),
    );
    check(
        "{$label}: empty paragraph is not an eyebrow",
        '<p></p>',
        $nodesRenderer->{$method}([['type' => 'paragraph', 'content' => []]]),
    );
    check(
        "{$label}: hardBreak-only paragraph is not an eyebrow",
        '<p><br></p>',
        $nodesRenderer->{$method}([['type' => 'paragraph', 'content' => [['type' => 'hardBreak']]]]),
    );
}

echo "\nHero — eyebrow line\n";

$eyebrowHeroBlock = [
    'fields' => [
        'eyebrow'    => 'Tom & <Jerry>',
        'heading'    => ['level' => 1, 'text' => 'Welcome'],
        'subheading' => ['level' => 2, 'text' => 'Subtitle'],
        'body'       => 'Body text.',
    ],
];
$eyebrowHero = callPrivate($importService, '_buildHeroInnerFields', [$eyebrowHeroBlock, false]);
check(
    'hero eyebrow: escaped paragraph sits before the h1 in the heading field',
    '<p><span class="eyebrows">Tom &amp; &lt;Jerry&gt;</span></p><h1>Welcome</h1>',
    $eyebrowHero['heading'] ?? null,
);
check('hero eyebrow: richText untouched', '<h2>Subtitle</h2><p>Body text.</p>', $eyebrowHero['richText'] ?? null);

$eyebrowHeroString = callPrivate($importService, '_buildHeroInnerFields', [['fields' => ['eyebrow' => 'Hi', 'heading' => 'Plain']], false]);
check(
    'hero eyebrow: also precedes a plain-string heading',
    '<p><span class="eyebrows">Hi</span></p><h1>Plain</h1>',
    $eyebrowHeroString['heading'] ?? null,
);

$eyebrowOnlyHero = callPrivate($importService, '_buildHeroInnerFields', [['fields' => ['eyebrow' => 'Solo & co']], false]);
check(
    'hero eyebrow with no heading: emitted alone in the heading field',
    '<p><span class="eyebrows">Solo &amp; co</span></p>',
    $eyebrowOnlyHero['heading'] ?? null,
);
$eyebrowEmptyHeadingHero = callPrivate($importService, '_buildHeroInnerFields', [['fields' => ['eyebrow' => 'Solo', 'heading' => '']], false]);
check(
    'hero eyebrow with empty heading: emitted alone in the heading field',
    '<p><span class="eyebrows">Solo</span></p>',
    $eyebrowEmptyHeadingHero['heading'] ?? null,
);

unset($eyebrowHeroBlock['fields']['eyebrow']);
$noEyebrowHero = callPrivate($importService, '_buildHeroInnerFields', [$eyebrowHeroBlock, false]);
check('hero without eyebrow: heading unchanged', '<h1>Welcome</h1>', $noEyebrowHero['heading'] ?? null);

$blankEyebrowHero = callPrivate($importService, '_buildHeroInnerFields', [['fields' => ['eyebrow' => '  ', 'heading' => 'Plain']], false]);
check('hero blank eyebrow: heading unchanged', '<h1>Plain</h1>', $blankEyebrowHero['heading'] ?? null);

// -----------------------------------------------------------------------------
// NodesRenderer — horizontalRule is a ContentiQ layout aide and must NEVER
// reach the CMS. The app now strips these at export, but renderDocument()
// (the raw-ProseMirror collection-child path) skips them defensively too, for
// older app payloads and legacy full-content syncs. render() (the flat
// block-serialised path) has no 'horizontalRule' arm at all — it already
// falls through to its default '' case, so it's covered here too as a
// standing invariant, not because its code changed.
// -----------------------------------------------------------------------------
echo "\nNodesRenderer — horizontalRule is never rendered\n";

check(
    'renderDocument: standalone horizontalRule → empty string, not <hr>',
    '',
    $nodesRenderer->renderDocument([
        ['type' => 'horizontalRule'],
    ]),
);

check(
    'renderDocument: horizontalRule between two paragraphs is skipped, paragraphs kept',
    '<p>Before.</p><p>After.</p>',
    $nodesRenderer->renderDocument([
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Before.']]],
        ['type' => 'horizontalRule'],
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'After.']]],
    ]),
);

check(
    'render() (flat blocks path): horizontalRule already falls through to empty string, unchanged',
    '',
    $nodesRenderer->render([
        ['type' => 'horizontalRule'],
    ]),
);

// -----------------------------------------------------------------------------
// Bracketed placeholder text is CONTENT — it is written through to richText.
//
// ContentiQ authors leave standalone bracketed strings ("[Infographic 1]",
// "[Client quote]", "[Product category grid]") in their copy as notes to the
// CMS-side editor. They are content and must survive the import intact. The
// ONE exception is the Collection Listing intro, below.
// -----------------------------------------------------------------------------
echo "\nNodesRenderer — bracketed placeholders are kept\n";

check(
    'render(): a standalone bracketed paragraph is rendered, not dropped',
    '<p>[Infographic 1]</p><p>Real copy.</p>',
    $nodesRenderer->render([
        ['type' => 'paragraph', 'text' => '[Infographic 1]'],
        ['type' => 'paragraph', 'text' => 'Real copy.'],
    ]),
);

// The Body Text path for collection children (the regression that prompted
// this: [Infographic 1]/[Infographic 2] vanishing from a News entry).
check(
    'renderDocument(): a standalone bracketed paragraph survives the Body Text path',
    '<p>[Infographic 1]</p><p>Real copy.</p>',
    $nodesRenderer->renderDocument([
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => '[Infographic 1]']]],
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Real copy.']]],
    ]),
);

check(
    'render(): a bracketed list item is kept alongside its siblings',
    '<ul><li>Real item</li><li>[Product category grid]</li></ul>',
    $nodesRenderer->render([
        ['type' => 'list', 'items' => ['Real item', '[Product category grid]']],
    ]),
);

check(
    'render(): a bracketed heading is kept',
    '<h2>[Client quote]</h2>',
    $nodesRenderer->render([
        ['type' => 'heading', 'level' => 2, 'text' => '[Client quote]'],
    ]),
);

// extractHeading() must not treat a bracketed H1 as special either — it is a
// real heading and a legitimate title candidate.
$bracketDoc = [
    ['type' => 'heading', 'attrs' => ['level' => 1], 'content' => [['type' => 'text', 'text' => '[Infographic 1]']]],
];
check(
    'extractHeading(): a bracketed H1 is treated as an ordinary heading',
    '[Infographic 1]',
    $nodesRenderer->extractHeading($bracketDoc, 1)['text'] ?? null,
);

// The Text / Text & Media / Custom / Global block handlers all reach richText
// through render(), so one assertion per handler proves the whole set.
echo "\nMatrixBuilder — blocks keep bracketed placeholders\n";

$keptNodes = [
    ['type' => 'paragraph', 'text' => '[Infographic 2]'],
    ['type' => 'paragraph', 'text' => 'Real copy.'],
];

check(
    '_handleNodes(): keeps bracketed text (Text, Custom, Global, Image Gallery)',
    '<p>[Infographic 2]</p><p>Real copy.</p>',
    callPrivate($matrixBuilder, '_handleNodes', ['richText', $keptNodes])['richText'] ?? null,
);

check(
    '_handleMediaNodes(): keeps bracketed text (Text & Media)',
    '<p>[Infographic 2]</p><p>Real copy.</p>',
    callPrivate($matrixBuilder, '_handleMediaNodes', ['richText', $keptNodes])['richText'] ?? null,
);

// -----------------------------------------------------------------------------
// The ONE exception — Collection Listing intros.
//
// _handleCollectionListingNodes() runs its own narrow regex
// (/^\[[^\[\]]*\b(listings?|grids?)\b[^\[\]]*\]$/i) because the rendered listing
// occupies that space in Craft, so "[Blog Listing]" would sit as literal text
// directly above the real listing. Vocabulary-limited on purpose: it only ever
// matches the words "listing" and "grid", and only on this one block.
// -----------------------------------------------------------------------------
echo "\nMatrixBuilder — collection listing intro placeholders (narrow regex)\n";

check(
    '_handleCollectionListingNodes(): "[Product grid]" is dropped, real copy kept',
    '<p>Real intro copy.</p>',
    callPrivate($matrixBuilder, '_handleCollectionListingNodes', [
        'introHtml',
        [
            ['type' => 'paragraph', 'text' => '[Product grid]'],
            ['type' => 'paragraph', 'text' => 'Real intro copy.'],
        ],
    ])['introHtml'] ?? null,
);

check(
    '_handleCollectionListingNodes(): "[Case study listing]" is dropped',
    '',
    callPrivate($matrixBuilder, '_handleCollectionListingNodes', [
        'introHtml',
        [
            ['type' => 'paragraph', 'text' => '[Case study listing]'],
        ],
    ])['introHtml'] ?? null,
);

// A bracketed string WITHOUT the listing/grid vocabulary is content even here.
check(
    '_handleCollectionListingNodes(): "[Infographic 1]" carries no listing vocabulary, so it is kept',
    '<p>[Infographic 1]</p>',
    callPrivate($matrixBuilder, '_handleCollectionListingNodes', [
        'introHtml',
        [
            ['type' => 'paragraph', 'text' => '[Infographic 1]'],
        ],
    ])['introHtml'] ?? null,
);

// -----------------------------------------------------------------------------
// The second exception — Image Gallery richText.
//
// Same rationale and same narrow shape as the Collection Listing intro above:
// the rendered gallery occupies that space in Craft, so "[Image gallery]"
// would sit as literal text directly above the real images. Vocabulary-limited
// to "gallery"/"galleries" and scoped to this one block.
// -----------------------------------------------------------------------------
echo "\nMatrixBuilder — Image Gallery placeholders (narrow regex)\n";

// Both casings occur in real AA data.
check(
    '_handleGalleryNodes(): "[Image gallery]" is dropped, real caption kept',
    '<p>Real caption.</p>',
    callPrivate($matrixBuilder, '_handleGalleryNodes', [
        'richText',
        [
            ['type' => 'paragraph', 'text' => '[Image gallery]'],
            ['type' => 'paragraph', 'text' => 'Real caption.'],
        ],
    ])['richText'] ?? null,
);

check(
    '_handleGalleryNodes(): "[Image Gallery]" (title case) is dropped too',
    '',
    callPrivate($matrixBuilder, '_handleGalleryNodes', [
        'richText',
        [['type' => 'paragraph', 'text' => '[Image Gallery]']],
    ])['richText'] ?? null,
);

check(
    '_handleGalleryNodes(): bare "[Gallery]" is dropped',
    '',
    callPrivate($matrixBuilder, '_handleGalleryNodes', [
        'richText',
        [['type' => 'paragraph', 'text' => '[Gallery]']],
    ])['richText'] ?? null,
);

// Vocabulary-limited: a bracketed string without "gallery" is content.
check(
    '_handleGalleryNodes(): "[Client quote]" carries no gallery vocabulary, so it is kept',
    '<p>[Client quote]</p>',
    callPrivate($matrixBuilder, '_handleGalleryNodes', [
        'richText',
        [['type' => 'paragraph', 'text' => '[Client quote]']],
    ])['richText'] ?? null,
);

// Mid-sentence brackets are never touched, matching the listing handler.
check(
    '_handleGalleryNodes(): "gallery" inside a sentence is untouched',
    '<p>See the [image gallery] below.</p>',
    callPrivate($matrixBuilder, '_handleGalleryNodes', [
        'richText',
        [['type' => 'paragraph', 'text' => 'See the [image gallery] below.']],
    ])['richText'] ?? null,
);

// Block-scoped: AA page 2730 (brookside) has "[Image gallery]" typed inside a
// CUSTOM block. That is content and must survive — the strip is per-handler.
check(
    '_handleNodes(): "[Image gallery]" inside a Custom block is NOT stripped',
    '<p>[Image gallery]</p>',
    callPrivate($matrixBuilder, '_handleNodes', [
        'richText',
        [['type' => 'paragraph', 'text' => '[Image gallery]']],
    ])['richText'] ?? null,
);

// Wiring: defaults.php must route the block through the new handler.
$galleryDefaults = require __DIR__ . '/../src/config/defaults.php';
check(
    "defaults.php: image_gallery's 'nodes' key uses the 'galleryNodes' handler",
    'galleryNodes',
    $galleryDefaults['image_gallery']['outerFields']['nodes'][1] ?? null,
);
check(
    "defaults.php: the custom block still uses the plain 'nodes' handler",
    'nodes',
    $galleryDefaults['custom']['outerFields']['nodes'][1] ?? null,
);

// -----------------------------------------------------------------------------
// Inline images — spec/INLINE-IMAGES-SPEC.md §3.1/§3.2. NodesRenderer::
// renderDocument()'s 'image' arm and ImportService::_missingInlineImageKeys().
// -----------------------------------------------------------------------------
echo "\nNodesRenderer — inline images (renderDocument 'image' arm)\n";

check(
    'renderDocument(): image with caption + credit',
    '<figure class="image"><img src="{asset:42:url}" alt="A view of the lab"><figcaption>Lab bench (Jane Doe)</figcaption></figure>',
    $nodesRenderer->renderDocument([
        [
            'type'  => 'image',
            'attrs' => [
                'key'     => 'proj/page/lab.jpg',
                'src'     => 'https://signed.example.com/lab.jpg',
                'alt'     => 'A view of the lab',
                'caption' => 'Lab bench',
                'credit'  => 'Jane Doe',
            ],
        ],
    ], ['proj/page/lab.jpg' => 42]),
);

check(
    'renderDocument(): image with caption only',
    '<figure class="image"><img src="{asset:42:url}" alt="A view of the lab"><figcaption>Lab bench</figcaption></figure>',
    $nodesRenderer->renderDocument([
        [
            'type'  => 'image',
            'attrs' => [
                'key'     => 'proj/page/lab.jpg',
                'alt'     => 'A view of the lab',
                'caption' => 'Lab bench',
                'credit'  => null,
            ],
        ],
    ], ['proj/page/lab.jpg' => 42]),
);

check(
    'renderDocument(): image with credit only',
    '<figure class="image"><img src="{asset:42:url}" alt="A view of the lab"><figcaption>Jane Doe</figcaption></figure>',
    $nodesRenderer->renderDocument([
        [
            'type'  => 'image',
            'attrs' => [
                'key'     => 'proj/page/lab.jpg',
                'alt'     => 'A view of the lab',
                'caption' => null,
                'credit'  => 'Jane Doe',
            ],
        ],
    ], ['proj/page/lab.jpg' => 42]),
);

check(
    'renderDocument(): image with neither caption nor credit → no <figcaption>',
    '<figure class="image"><img src="{asset:42:url}" alt="A view of the lab"></figure>',
    $nodesRenderer->renderDocument([
        [
            'type'  => 'image',
            'attrs' => [
                'key'     => 'proj/page/lab.jpg',
                'alt'     => 'A view of the lab',
                'caption' => null,
                'credit'  => null,
            ],
        ],
    ], ['proj/page/lab.jpg' => 42]),
);

check(
    'renderDocument(): key not in map → figure omitted entirely',
    '',
    $nodesRenderer->renderDocument([
        [
            'type'  => 'image',
            'attrs' => [
                'key'     => 'proj/page/missing.jpg',
                'alt'     => 'Missing',
                'caption' => 'Missing',
                'credit'  => null,
            ],
        ],
    ], ['proj/page/lab.jpg' => 42]),
);

check(
    'renderDocument(): empty alt → alt="" (not dropped, not "null")',
    '<figure class="image"><img src="{asset:42:url}" alt=""><figcaption>Lab bench</figcaption></figure>',
    $nodesRenderer->renderDocument([
        [
            'type'  => 'image',
            'attrs' => [
                'key'     => 'proj/page/lab.jpg',
                'alt'     => '',
                'caption' => 'Lab bench',
                'credit'  => null,
            ],
        ],
    ], ['proj/page/lab.jpg' => 42]),
);

// Existing-caller behaviour is unchanged: a doc with no image nodes renders
// identically whether or not a caller passes an $assetIds map.
$noImageDoc = [
    ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Ordinary paragraph.']]],
    ['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [['type' => 'text', 'text' => 'A heading']]],
];
check(
    'renderDocument(): no $assetIds argument — unchanged from before this change',
    '<p>Ordinary paragraph.</p><h2>A heading</h2>',
    $nodesRenderer->renderDocument($noImageDoc),
);
check(
    'renderDocument(): a non-empty $assetIds map does not affect a doc with no image nodes',
    '<p>Ordinary paragraph.</p><h2>A heading</h2>',
    $nodesRenderer->renderDocument($noImageDoc, ['proj/page/lab.jpg' => 42]),
);

// ---------------------------------------------------------------------------
// renderDocument() — table and details arms (1.42.0, pre-P3 consumer fix).
// ---------------------------------------------------------------------------

echo "\nNodesRenderer — renderDocument table + details\n";

$dp = fn (string $t) => ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $t]]];
$dcell = fn (string $type, array $content, array $attrs = []) => ['type' => $type, 'attrs' => $attrs, 'content' => $content];
$dtd = fn (string $t, array $attrs = []) => $dcell('tableCell', [$dp($t)], $attrs);
$dth = fn (string $t, array $attrs = []) => $dcell('tableHeader', [$dp($t)], $attrs);
$drow = fn (array $cells) => ['type' => 'tableRow', 'content' => $cells];
$dtable = fn (array $rows) => ['type' => 'table', 'content' => $rows];

check(
    'renderDocument table: header row → thead/th, rest tbody/td',
    '<table><thead><tr><th>A</th><th>B</th></tr></thead><tbody><tr><td>1</td><td>2</td></tr></tbody></table>',
    $nodesRenderer->renderDocument([$dtable([$drow([$dth('A'), $dth('B')]), $drow([$dtd('1'), $dtd('2')])])]),
);

check(
    'renderDocument table: no header row → tbody only',
    '<table><tbody><tr><td>1</td></tr></tbody></table>',
    $nodesRenderer->renderDocument([$dtable([$drow([$dtd('1')])])]),
);

check(
    'renderDocument table: mixed header/non-header first row → no thead, th kept',
    '<table><tbody><tr><th>Row</th><td>x</td></tr></tbody></table>',
    $nodesRenderer->renderDocument([$dtable([$drow([$dth('Row'), $dtd('x')])])]),
);

check(
    'renderDocument table: header rowspan crossing into body → no thead, all tbody, th kept',
    '<table><tbody><tr><th rowspan="2">H</th><th>I</th></tr><tr><td>1</td></tr></tbody></table>',
    $nodesRenderer->renderDocument([$dtable([
        $drow([$dth('H', ['rowspan' => 2]), $dth('I')]),
        $drow([$dtd('1')]),
    ])]),
);

check(
    'renderDocument table: header rowspan inside the header block keeps thead',
    '<table><thead><tr><th rowspan="2">H</th><th>I</th></tr><tr><th>J</th></tr></thead><tbody><tr><td>1</td><td>2</td></tr></tbody></table>',
    $nodesRenderer->renderDocument([$dtable([
        $drow([$dth('H', ['rowspan' => 2]), $dth('I')]),
        $drow([$dth('J')]),
        $drow([$dtd('1'), $dtd('2')]),
    ])]),
);

check(
    'renderDocument table: colspan and rowspan written when > 1',
    '<table><tbody><tr><td colspan="2" rowspan="3">A</td></tr></tbody></table>',
    $nodesRenderer->renderDocument([$dtable([$drow([$dtd('A', ['colspan' => 2, 'rowspan' => 3])])])]),
);

check(
    'renderDocument table: span of 1 is not written',
    '<table><tbody><tr><td>A</td></tr></tbody></table>',
    $nodesRenderer->renderDocument([$dtable([$drow([$dtd('A', ['colspan' => 1, 'rowspan' => 1])])])]),
);

check(
    'renderDocument table: numeric string span → int',
    '<table><tbody><tr><td colspan="3">A</td></tr></tbody></table>',
    $nodesRenderer->renderDocument([$dtable([$drow([$dtd('A', ['colspan' => '3'])])])]),
);

check(
    'renderDocument table: non-numeric string span → 1 (not written)',
    '<table><tbody><tr><td>A</td></tr></tbody></table>',
    $nodesRenderer->renderDocument([$dtable([$drow([$dtd('A', ['colspan' => '2"><script>', 'rowspan' => 'abc'])])])]),
);

check(
    'renderDocument table: negative span → 1',
    '<table><tbody><tr><td>A</td></tr></tbody></table>',
    $nodesRenderer->renderDocument([$dtable([$drow([$dtd('A', ['colspan' => -4, 'rowspan' => 0])])])]),
);

check(
    'renderDocument table: float span → truncated int',
    '<table><tbody><tr><td colspan="2">A</td></tr></tbody></table>',
    $nodesRenderer->renderDocument([$dtable([$drow([$dtd('A', ['colspan' => 2.7])])])]),
);

check(
    'renderDocument table: huge span clamped to 100',
    '<table><tbody><tr><td colspan="100" rowspan="100">A</td></tr></tbody></table>',
    $nodesRenderer->renderDocument([$dtable([$drow([$dtd('A', ['colspan' => 99999, 'rowspan' => 99999])])])]),
);

check(
    'renderDocument table: injected attrs (colwidth, style, class, onclick) never reach the HTML',
    '<table><tbody><tr><td colspan="2">A</td></tr></tbody></table>',
    $nodesRenderer->renderDocument([[
        'type'    => 'table',
        'attrs'   => ['class' => 'evil', 'style' => 'x'],
        'content' => [$drow([$dtd('A', [
            'colspan' => 2, 'colwidth' => [100, 200], 'style' => 'background:red',
            'class' => 'x', 'onclick' => 'alert(1)', 'data-x' => '"><b>',
        ])])],
    ]]),
);

check(
    'renderDocument table: multi-block cell renders each block',
    '<table><tbody><tr><td><p>One</p><p>Two</p></td></tr></tbody></table>',
    $nodesRenderer->renderDocument([$dtable([$drow([$dcell('tableCell', [$dp('One'), $dp('Two')])])])]),
);

check(
    'renderDocument table: list in a cell keeps its list markup',
    '<table><tbody><tr><td><ul><li>a</li><li>b</li></ul></td></tr></tbody></table>',
    $nodesRenderer->renderDocument([$dtable([$drow([$dcell('tableCell', [[
        'type' => 'bulletList',
        'content' => [
            ['type' => 'listItem', 'content' => [$dp('a')]],
            ['type' => 'listItem', 'content' => [$dp('b')]],
        ],
    ]])])])]),
);

check(
    'renderDocument table: empty cell → empty td (both no content and empty paragraph)',
    '<table><tbody><tr><td></td><td></td></tr></tbody></table>',
    $nodesRenderer->renderDocument([$dtable([$drow([
        ['type' => 'tableCell'],
        $dcell('tableCell', [['type' => 'paragraph']]),
    ])])]),
);

check(
    'renderDocument table: ragged rows are emitted as given (no padding)',
    '<table><tbody><tr><td>1</td><td>2</td><td>3</td></tr><tr><td>4</td></tr></tbody></table>',
    $nodesRenderer->renderDocument([$dtable([
        $drow([$dtd('1'), $dtd('2'), $dtd('3')]),
        $drow([$dtd('4')]),
    ])]),
);

check(
    'renderDocument table: a row whose content is not an array is skipped, table still renders',
    '<table><tbody><tr><td>1</td></tr></tbody></table>',
    $nodesRenderer->renderDocument([$dtable([
        ['type' => 'tableRow', 'content' => 'oops'],
        $drow([$dtd('1')]),
    ])]),
);

check(
    'renderDocument table: no rows → empty string',
    '',
    $nodesRenderer->renderDocument([['type' => 'table', 'content' => []]]),
);

check(
    'renderDocument table: marks, links and escaping in cells',
    '<table><tbody><tr><td><strong>B</strong> &lt;i&gt; &amp; <a href="https://example.com/x">link</a></td></tr></tbody></table>',
    $nodesRenderer->renderDocument([$dtable([$drow([$dcell('tableCell', [[
        'type' => 'paragraph',
        'content' => [
            ['type' => 'text', 'text' => 'B', 'marks' => [['type' => 'bold']]],
            ['type' => 'text', 'text' => ' <i> & '],
            ['type' => 'text', 'text' => 'link', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'https://example.com/x']]]],
        ],
    ]])])])]),
);

check(
    'renderDocument table: a table inside a list item',
    '<ul><li>Intro<table><tbody><tr><td>1</td></tr></tbody></table></li></ul>',
    $nodesRenderer->renderDocument([[
        'type' => 'bulletList',
        'content' => [['type' => 'listItem', 'content' => [$dp('Intro'), $dtable([$drow([$dtd('1')])])]]],
    ]]),
);

check(
    'renderDocument table: a table inside a blockquote',
    '<blockquote><p>Q</p><table><tbody><tr><td>1</td></tr></tbody></table></blockquote>',
    $nodesRenderer->renderDocument([[
        'type' => 'blockquote',
        'content' => [$dp('Q'), $dtable([$drow([$dtd('1')])])],
    ]]),
);

check(
    'renderDocument table: a stray tableRow/tableCell outside a table is skipped',
    '',
    $nodesRenderer->renderDocument([$drow([$dtd('x')]), $dtd('y')]),
);

$ddetails = fn (array $summary, array $body) => [
    'type' => 'details',
    'content' => [
        ['type' => 'detailsSummary', 'content' => $summary],
        ['type' => 'detailsContent', 'content' => $body],
    ],
];

// Degraded shape: craft-starter's articleBody and contentiqContent carry the
// details/summary allow-list (purifier hook in its ckeditor-accordion module +
// the field's CKEditor htmlSupport). On a site WITHOUT that module the
// purifier strips <details>/<summary> on save; on a site WITHOUT the field's
// htmlSupport allow-list CKEditor drops them when the entry is opened and
// saved in the CP. This renderer deliberately emits <summary> followed only by
// block-level body content — never bare inline text outside <summary> — so the
// stripped result is the summary text followed by valid <p>/<ul> blocks, not
// loose text glued to the body.
check(
    'renderDocument details: summary + multi-paragraph body',
    '<details><summary>Q?</summary><p>One</p><p>Two</p></details>',
    $nodesRenderer->renderDocument([$ddetails([['type' => 'text', 'text' => 'Q?']], [$dp('One'), $dp('Two')])]),
);

check(
    'renderDocument details: nested list in the body',
    '<details><summary>Q</summary><ul><li>a</li><li>b</li></ul></details>',
    $nodesRenderer->renderDocument([$ddetails([['type' => 'text', 'text' => 'Q']], [[
        'type' => 'bulletList',
        'content' => [
            ['type' => 'listItem', 'content' => [$dp('a')]],
            ['type' => 'listItem', 'content' => [$dp('b')]],
        ],
    ]])]),
);

check(
    'renderDocument details: empty summary → body blocks only, no <details>',
    '<p>Body</p>',
    $nodesRenderer->renderDocument([$ddetails([], [$dp('Body')])]),
);

check(
    'renderDocument details: empty summary and empty body → empty string',
    '',
    $nodesRenderer->renderDocument([$ddetails([], [])]),
);

check(
    'renderDocument details: marks, links and escaping in the summary',
    '<details><summary><strong>A</strong> &lt;b&gt; &amp; <a href="https://example.com/y">go</a></summary><p>x</p></details>',
    $nodesRenderer->renderDocument([$ddetails([
        ['type' => 'text', 'text' => 'A', 'marks' => [['type' => 'bold']]],
        ['type' => 'text', 'text' => ' <b> & '],
        ['type' => 'text', 'text' => 'go', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'https://example.com/y']]]],
    ], [$dp('x')])]),
);

check(
    'renderDocument details: a table inside the body',
    '<details><summary>Q</summary><table><tbody><tr><td>1</td></tr></tbody></table></details>',
    $nodesRenderer->renderDocument([$ddetails([['type' => 'text', 'text' => 'Q']], [$dtable([$drow([$dtd('1')])])])]),
);

check(
    'renderDocument details: a details block inside a blockquote and a list item',
    '<blockquote><details><summary>Q</summary><p>A</p></details></blockquote><ul><li><details><summary>Q</summary><p>A</p></details></li></ul>',
    $nodesRenderer->renderDocument([
        ['type' => 'blockquote', 'content' => [$ddetails([['type' => 'text', 'text' => 'Q']], [$dp('A')])]],
        ['type' => 'bulletList', 'content' => [['type' => 'listItem', 'content' => [$ddetails([['type' => 'text', 'text' => 'Q']], [$dp('A')])]]]],
    ]),
);

echo "\nImportService — _missingInlineImageKeys() (spec/INLINE-IMAGES-SPEC.md §3.2)\n";

check(
    '_missingInlineImageKeys(): a resolved key is not reported missing',
    [],
    callPrivate($importService, '_missingInlineImageKeys', [
        [['type' => 'image', 'attrs' => ['key' => 'proj/page/lab.jpg']]],
        ['proj/page/lab.jpg' => 42],
    ]),
);

check(
    '_missingInlineImageKeys(): an unresolved key is reported once',
    ['proj/page/missing.jpg'],
    callPrivate($importService, '_missingInlineImageKeys', [
        [['type' => 'image', 'attrs' => ['key' => 'proj/page/missing.jpg']]],
        ['proj/page/lab.jpg' => 42],
    ]),
);

check(
    '_missingInlineImageKeys(): a doc with no image nodes reports nothing',
    [],
    callPrivate($importService, '_missingInlineImageKeys', [
        [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'No images here.']]]],
        [],
    ]),
);

// -----------------------------------------------------------------------------
// ContentIQ producer warnings — the wire's top-level `warnings: string[]`
// (always present, often empty) surfaced into a page result, prefixed
// "ContentiQ: " — see ImportService::_mergeProducerWarnings().
// -----------------------------------------------------------------------------
echo "\nImportService — _mergeProducerWarnings() (ContentIQ top-level warnings[])\n";

check(
    '_mergeProducerWarnings(): two producer warnings both appear, prefixed',
    [
        "ContentiQ: Inline image 'foo/bar.jpg' could not be resolved and was omitted from Body Text.",
        'ContentiQ: Something else the producer flagged.',
    ],
    callPrivate($importService, '_mergeProducerWarnings', [
        [
            'warnings' => [
                "Inline image 'foo/bar.jpg' could not be resolved and was omitted from Body Text.",
                'Something else the producer flagged.',
            ],
        ],
        [],
    ]),
);

check(
    '_mergeProducerWarnings(): existing plugin-raised warnings are kept, producer warning appended after',
    [
        'Plugin-raised warning.',
        "ContentiQ: Inline image 'foo/bar.jpg' could not be resolved and was omitted from Body Text.",
    ],
    callPrivate($importService, '_mergeProducerWarnings', [
        ['warnings' => ["Inline image 'foo/bar.jpg' could not be resolved and was omitted from Body Text."]],
        ['Plugin-raised warning.'],
    ]),
);

// Old payloads without the key must behave exactly as today — nothing added,
// the existing warnings array comes back unchanged.
check(
    '_mergeProducerWarnings(): payload without the "warnings" key is unchanged',
    ['Plugin-raised warning.'],
    callPrivate($importService, '_mergeProducerWarnings', [
        ['document' => ['slug' => 'no-warnings-key']],
        ['Plugin-raised warning.'],
    ]),
);

// A non-array `warnings` value (malformed payload) is defensive-dropped, not fatal.
check(
    '_mergeProducerWarnings(): non-array "warnings" value is dropped, no fatal',
    ['Plugin-raised warning.'],
    callPrivate($importService, '_mergeProducerWarnings', [
        ['warnings' => 'not-an-array'],
        ['Plugin-raised warning.'],
    ]),
);

// A `warnings` array containing non-string items drops just those items —
// the string items alongside them are still merged, no fatal.
check(
    '_mergeProducerWarnings(): non-string items in the array are dropped, string siblings kept',
    ['ContentiQ: A real warning.'],
    callPrivate($importService, '_mergeProducerWarnings', [
        ['warnings' => [123, null, ['nested' => 'array'], 'A real warning.', false]],
        [],
    ]),
);

// Dedup: an identical prefixed entry already present (e.g. importPage()
// merging once, then _importCollectionChild() merging again for the same
// page) is not duplicated.
check(
    '_mergeProducerWarnings(): dedupes against an identical existing entry',
    ['ContentiQ: Duplicate warning.'],
    callPrivate($importService, '_mergeProducerWarnings', [
        ['warnings' => ['Duplicate warning.']],
        ['ContentiQ: Duplicate warning.'],
    ]),
);

// -----------------------------------------------------------------------------
// LinkRewriter — root-relative links → entry reference tags. Craft's own
// HtmlField::serializeValue() reference-tag rewrite only fires for hrefs
// that start with the site's base URL; ContentiQ exports root-relative
// hrefs, so this helper does the same job (plus the Hyper Url → Entry
// upgrade) for those. Pure PHP, no Craft/Hyper dependency — resolution is
// injected via $resolve.
// -----------------------------------------------------------------------------
echo "\nLinkRewriter — root-relative links → entry reference tags\n";

require __DIR__ . '/../src/helpers/LinkRewriter.php';

use matrixcreate\contentiqimporter\helpers\LinkRewriter;

$resolve = fn(string $uri): ?int => ['' => 1, 'about/team' => 42, 'blog/hello-world' => 7][$uri] ?? null;
$siteId  = 1;

check('isRootRelativeHref(): "/" is root-relative', true, LinkRewriter::isRootRelativeHref('/'));
check('isRootRelativeHref(): "/a/b" is root-relative', true, LinkRewriter::isRootRelativeHref('/a/b'));
check('isRootRelativeHref(): "//cdn.example.com/x" (protocol-relative) is not', false, LinkRewriter::isRootRelativeHref('//cdn.example.com/x'));
check('isRootRelativeHref(): "#top" (anchor) is not', false, LinkRewriter::isRootRelativeHref('#top'));
check('isRootRelativeHref(): "" (empty) is not', false, LinkRewriter::isRootRelativeHref(''));
check('isRootRelativeHref(): "mailto:a@b.c" is not', false, LinkRewriter::isRootRelativeHref('mailto:a@b.c'));
check('isRootRelativeHref(): "tel:+44" is not', false, LinkRewriter::isRootRelativeHref('tel:+44'));
check('isRootRelativeHref(): "https://x.y/z" is not', false, LinkRewriter::isRootRelativeHref('https://x.y/z'));
check('isRootRelativeHref(): "{entry:1@1:url}" (existing reference tag) is not', false, LinkRewriter::isRootRelativeHref('{entry:1@1:url}'));
check('isRootRelativeHref(): "relative/path" (no leading slash) is not', false, LinkRewriter::isRootRelativeHref('relative/path'));

$homepage = LinkRewriter::rewriteHtml('<p><a href="/">Home</a></p>', $resolve, $siteId);
check('rewriteHtml(): homepage "/" resolves via the empty uri', '<p><a href="{entry:1@1:url||/}">Home</a></p>', $homepage['html']);
check('rewriteHtml(): homepage — resolved count', 1, $homepage['resolved']);
check('rewriteHtml(): homepage — no unresolved', [], $homepage['unresolved']);

$nested = LinkRewriter::rewriteHtml("<a class=\"x\" href='/about/team' target=\"_blank\">Team</a>", $resolve, $siteId);
check(
    'rewriteHtml(): nested path, single-quoted href, other attributes preserved in place',
    "<a class=\"x\" href='{entry:42@1:url||/about/team}' target=\"_blank\">Team</a>",
    $nested['html']
);

$queryFragment = LinkRewriter::rewriteHtml('<a href="/about/team?utm=1#staff">Team</a>', $resolve, $siteId);
check(
    'rewriteHtml(): query + fragment carried outside the reference tag, fallback is the bare path',
    '<a href="{entry:42@1:url||/about/team}?utm=1#staff">Team</a>',
    $queryFragment['html']
);

$queryOnly = LinkRewriter::rewriteHtml('<a href="/about/team?utm=1">Team</a>', $resolve, $siteId);
check(
    'rewriteHtml(): query only carried outside the reference tag',
    '<a href="{entry:42@1:url||/about/team}?utm=1">Team</a>',
    $queryOnly['html']
);

$fragmentOnly = LinkRewriter::rewriteHtml('<a href="/about/team#staff">Team</a>', $resolve, $siteId);
check(
    'rewriteHtml(): fragment only carried outside the reference tag',
    '<a href="{entry:42@1:url||/about/team}#staff">Team</a>',
    $fragmentOnly['html']
);

// A literal '}' anywhere in the href — including inside the fragment —
// can't be safely rewritten (no escape in the `||` fallback text), so the
// whole <a> is left untouched, same as the existing bare-path guard.
$braceInFragment = '<a href="/about/team#sta}ff">Team</a>';
$braceInFragmentResult = LinkRewriter::rewriteHtml($braceInFragment, $resolve, $siteId);
check('rewriteHtml(): "}" inside the fragment leaves the href untouched', $braceInFragment, $braceInFragmentResult['html']);

$missing = LinkRewriter::rewriteHtml('<a href="/missing/page">Nope</a>', $resolve, $siteId);
check('rewriteHtml(): unresolved href is left unchanged', '<a href="/missing/page">Nope</a>', $missing['html']);
check('rewriteHtml(): unresolved href — resolved count', 0, $missing['resolved']);
check('rewriteHtml(): unresolved href — unresolved list', ['/missing/page'], $missing['unresolved']);

// Same missing path linked twice — the resolve() memo cache must not stop
// it being recorded, but it must only appear once, in first-seen order.
$mixed = LinkRewriter::rewriteHtml(
    '<p><a href="/about/team">Team</a> <a href="/missing/page">Nope</a> <a href="/missing/page">Nope again</a></p>',
    $resolve,
    $siteId
);
check('rewriteHtml(): same missing path linked twice is listed once, in first-seen order', ['/missing/page'], $mixed['unresolved']);
check('rewriteHtml(): mixed resolved+unresolved — resolved count', 1, $mixed['resolved']);

// Anchors, protocol-relative, mailto, https, an already-rewritten reference
// tag, and an <img src> (never touched — only <a href> is in scope) must
// all pass through byte-identical.
$untouched = '<p><a href="#top">Top</a> <a href="//cdn.example.com/x">CDN</a> <a href="mailto:a@b.c">Mail</a> '
    . '<a href="https://x.y/z">Ext</a> <a href="{entry:1@1:url}">Ref</a></p><img src="/images/x.jpg">';
$untouchedResult = LinkRewriter::rewriteHtml($untouched, $resolve, $siteId);
check('rewriteHtml(): skipped hrefs and img src are byte-identical to the input', $untouched, $untouchedResult['html']);
check('rewriteHtml(): nothing touched — resolved count', 0, $untouchedResult['resolved']);
check('rewriteHtml(): nothing touched — unresolved list', [], $untouchedResult['unresolved']);

// A hyphenated attribute that merely ends in "href" (data-href) is not an
// href — the real href on the same tag is rewritten, the data attribute is not.
$dataHref       = '<a data-href="/about/team" href="/about/team">Team</a>';
$dataHrefResult = LinkRewriter::rewriteHtml($dataHref, $resolve, $siteId);
check('rewriteHtml(): data-href is left alone while href is rewritten',
    '<a data-href="/about/team" href="{entry:42@1:url||/about/team}">Team</a>', $dataHrefResult['html']);

// A stray linkSiteId on the source Url link never overrides the resolved site.
$siteOverride = LinkRewriter::upgradeHyperLink(
    ['type' => 'verbb\\hyper\\links\\Url', 'handle' => 'default-verbb-hyper-links-url', 'linkValue' => '/about/team', 'linkSiteId' => 99],
    $resolve, 'default-verbb-hyper-links-entry', $siteId,
);
check('upgradeHyperLink(): source linkSiteId cannot override the resolved site id', 1, $siteOverride['linkSiteId'] ?? null);

$firstPass  = LinkRewriter::rewriteHtml('<p><a href="/about/team">Team</a></p>', $resolve, $siteId);
$secondPass = LinkRewriter::rewriteHtml($firstPass['html'], $resolve, $siteId);
check('rewriteHtml(): idempotent — re-running on its own output changes nothing', $firstPass['html'], $secondPass['html']);
check('rewriteHtml(): idempotent — second pass resolves nothing further', 0, $secondPass['resolved']);

check(
    'upgradeHyperLink(): Url link upgraded to Entry, carried keys preserved in order',
    [
        'type'       => 'verbb\\hyper\\links\\Entry',
        'handle'     => 'default-verbb-hyper-links-entry',
        'linkValue'  => [42],
        'linkSiteId' => 1,
        'linkText'   => 'Read more',
        'linkClass'  => 'btn btn-primary',
        'newWindow'  => true,
    ],
    LinkRewriter::upgradeHyperLink(
        [
            'type'      => LinkRewriter::URL_LINK_TYPE,
            'linkValue' => '/about/team',
            'linkText'  => 'Read more',
            'linkClass' => 'btn btn-primary',
            'newWindow' => true,
        ],
        $resolve,
        'default-verbb-hyper-links-entry',
        $siteId
    )
);

check(
    'upgradeHyperLink(): already an Entry link — null',
    null,
    LinkRewriter::upgradeHyperLink(
        ['type' => LinkRewriter::ENTRY_LINK_TYPE, 'linkValue' => [42]],
        $resolve,
        'default-verbb-hyper-links-entry',
        $siteId
    )
);
check(
    'upgradeHyperLink(): absolute https:// value — null',
    null,
    LinkRewriter::upgradeHyperLink(
        ['type' => LinkRewriter::URL_LINK_TYPE, 'linkValue' => 'https://x/y'],
        $resolve,
        'default-verbb-hyper-links-entry',
        $siteId
    )
);
check(
    'upgradeHyperLink(): value with a query string — upgrades with urlSuffix',
    [
        'type'       => 'verbb\\hyper\\links\\Entry',
        'handle'     => 'default-verbb-hyper-links-entry',
        'linkValue'  => [42],
        'linkSiteId' => 1,
        'urlSuffix'  => '?x=1',
    ],
    LinkRewriter::upgradeHyperLink(
        ['type' => LinkRewriter::URL_LINK_TYPE, 'linkValue' => '/about/team?x=1'],
        $resolve,
        'default-verbb-hyper-links-entry',
        $siteId
    )
);
check(
    'upgradeHyperLink(): value with a fragment only — upgrades with urlSuffix',
    [
        'type'       => 'verbb\\hyper\\links\\Entry',
        'handle'     => 'default-verbb-hyper-links-entry',
        'linkValue'  => [42],
        'linkSiteId' => 1,
        'urlSuffix'  => '#tab02-hero',
    ],
    LinkRewriter::upgradeHyperLink(
        ['type' => LinkRewriter::URL_LINK_TYPE, 'linkValue' => '/about/team#tab02-hero'],
        $resolve,
        'default-verbb-hyper-links-entry',
        $siteId
    )
);
check(
    'upgradeHyperLink(): value with query and fragment — urlSuffix carries both in order',
    [
        'type'       => 'verbb\\hyper\\links\\Entry',
        'handle'     => 'default-verbb-hyper-links-entry',
        'linkValue'  => [42],
        'linkSiteId' => 1,
        'urlSuffix'  => '?x=1#tab02-hero',
    ],
    LinkRewriter::upgradeHyperLink(
        ['type' => LinkRewriter::URL_LINK_TYPE, 'linkValue' => '/about/team?x=1#tab02-hero'],
        $resolve,
        'default-verbb-hyper-links-entry',
        $siteId
    )
);
check(
    'upgradeHyperLink(): value with no suffix preserves an existing urlSuffix verbatim',
    [
        'type'       => 'verbb\\hyper\\links\\Entry',
        'handle'     => 'default-verbb-hyper-links-entry',
        'linkValue'  => [42],
        'linkSiteId' => 1,
        'urlSuffix'  => '#legacy',
    ],
    LinkRewriter::upgradeHyperLink(
        ['type' => LinkRewriter::URL_LINK_TYPE, 'linkValue' => '/about/team', 'urlSuffix' => '#legacy'],
        $resolve,
        'default-verbb-hyper-links-entry',
        $siteId
    )
);
check(
    'upgradeHyperLink(): value\'s own suffix wins over an existing urlSuffix',
    [
        'type'       => 'verbb\\hyper\\links\\Entry',
        'handle'     => 'default-verbb-hyper-links-entry',
        'linkValue'  => [42],
        'linkSiteId' => 1,
        'urlSuffix'  => '#tab02-hero',
    ],
    LinkRewriter::upgradeHyperLink(
        ['type' => LinkRewriter::URL_LINK_TYPE, 'linkValue' => '/about/team#tab02-hero', 'urlSuffix' => '#legacy'],
        $resolve,
        'default-verbb-hyper-links-entry',
        $siteId
    )
);
check(
    'upgradeHyperLink(): protocol-relative value with a fragment — still refused',
    null,
    LinkRewriter::upgradeHyperLink(
        ['type' => LinkRewriter::URL_LINK_TYPE, 'linkValue' => '//evil.com/x#y'],
        $resolve,
        'default-verbb-hyper-links-entry',
        $siteId
    )
);
check(
    'upgradeHyperLink(): unresolved path — null',
    null,
    LinkRewriter::upgradeHyperLink(
        ['type' => LinkRewriter::URL_LINK_TYPE, 'linkValue' => '/missing'],
        $resolve,
        'default-verbb-hyper-links-entry',
        $siteId
    )
);
check(
    'upgradeHyperLink(): linkValue given as an array still upgrades using its first scalar',
    [
        'type'       => 'verbb\\hyper\\links\\Entry',
        'handle'     => 'default-verbb-hyper-links-entry',
        'linkValue'  => [42],
        'linkSiteId' => 1,
    ],
    LinkRewriter::upgradeHyperLink(
        ['type' => LinkRewriter::URL_LINK_TYPE, 'linkValue' => ['/about/team']],
        $resolve,
        'default-verbb-hyper-links-entry',
        $siteId
    )
);

check(
    'hyperLinkPath(): Url link with a root-relative path — returns the path',
    '/about/team',
    LinkRewriter::hyperLinkPath(['type' => LinkRewriter::URL_LINK_TYPE, 'linkValue' => '/about/team'])
);
check(
    'hyperLinkPath(): Entry-typed link — null',
    null,
    LinkRewriter::hyperLinkPath(['type' => LinkRewriter::ENTRY_LINK_TYPE, 'linkValue' => [42]])
);
check(
    'hyperLinkPath(): absolute https:// value — null',
    null,
    LinkRewriter::hyperLinkPath(['type' => LinkRewriter::URL_LINK_TYPE, 'linkValue' => 'https://x/y'])
);
check(
    'hyperLinkPath(): value with a query string — returns the bare path',
    '/about/team',
    LinkRewriter::hyperLinkPath(['type' => LinkRewriter::URL_LINK_TYPE, 'linkValue' => '/about/team?x=1'])
);
check(
    'hyperLinkPath(): value with query and fragment — returns the bare path',
    '/about/team',
    LinkRewriter::hyperLinkPath(['type' => LinkRewriter::URL_LINK_TYPE, 'linkValue' => '/about/team?x=1#tab02-hero'])
);
check(
    'hyperLinkPath(): protocol-relative value with a fragment — null',
    null,
    LinkRewriter::hyperLinkPath(['type' => LinkRewriter::URL_LINK_TYPE, 'linkValue' => '//evil.com/x#y'])
);

// -----------------------------------------------------------------------------
// RedirectService — pure legacy-URL → path normalisation (PASS 4). The rest
// of RedirectService::sweep() talks to Craft/Retour directly and has no
// standalone coverage here — same gap LinkSweepService's own field walk has,
// for the same reason (no live Craft test harness in this repo).
// -----------------------------------------------------------------------------
echo "\nRedirectService — legacy URL path normalisation\n";

require __DIR__ . '/../src/services/RedirectService.php';

use matrixcreate\contentiqimporter\services\RedirectService;

check(
    'legacyUrlToPath(): absolute URL with a path — scheme/host dropped, trailing slash added',
    '/parent/child/',
    RedirectService::legacyUrlToPath('https://old-site.example.com/parent/child')
);
check(
    'legacyUrlToPath(): query string and fragment dropped, trailing slash added',
    '/parent/child/',
    RedirectService::legacyUrlToPath('https://old-site.example.com/parent/child?utm=1#frag')
);
check(
    'legacyUrlToPath(): bare domain (no path) normalises to "/"',
    '/',
    RedirectService::legacyUrlToPath('https://old-site.example.com')
);
check(
    'legacyUrlToPath(): domain with trailing slash stays "/"',
    '/',
    RedirectService::legacyUrlToPath('https://old-site.example.com/')
);
check(
    'legacyUrlToPath(): root-relative input passes through with a leading slash, trailing slash added',
    '/parent/child/',
    RedirectService::legacyUrlToPath('/parent/child')
);
check(
    'legacyUrlToPath(): empty string — null',
    null,
    RedirectService::legacyUrlToPath('')
);
check(
    'legacyUrlToPath(): whitespace-only string — null',
    null,
    RedirectService::legacyUrlToPath('   ')
);
check(
    'legacyUrlToPath(): already-trailing-slash input stays canonical',
    '/about-us/',
    RedirectService::legacyUrlToPath('https://old-site.example.com/about-us/')
);
check(
    'legacyUrlToPath(): repeated trailing slashes collapsed to one',
    '/a/b/',
    RedirectService::legacyUrlToPath('https://old-site.example.com/a/b//')
);
check(
    'legacyUrlToPath(): root path with repeated slashes still normalises to "/", not "//"',
    '/',
    RedirectService::legacyUrlToPath('https://old-site.example.com///')
);
check(
    'legacyUrlToPath(): query string dropped AND trailing slash added together',
    '/about-us/',
    RedirectService::legacyUrlToPath('https://old-site.example.com/about-us/?ref=1')
);
check(
    'legacyUrlToPath(): file-like last segment (.html) never gets a trailing slash',
    '/roofing.html',
    RedirectService::legacyUrlToPath('https://old-site.example.com/roofing.html')
);
check(
    'legacyUrlToPath(): file-like last segment (.php) with a query string — extension kept, no trailing slash, query dropped',
    '/index.php',
    RedirectService::legacyUrlToPath('https://old-site.example.com/index.php?x=1')
);
check(
    'legacyUrlToPath(): multi-segment path already carrying a trailing slash stays exactly that',
    '/blog/2019/post/',
    RedirectService::legacyUrlToPath('https://old-site.example.com/blog/2019/post/')
);

check(
    'sourceVariants(): ordinary path — both slash forms, slash form first',
    ['/old-kitchens/', '/old-kitchens'],
    RedirectService::sourceVariants('/old-kitchens/')
);
check(
    'sourceVariants(): root — one form only',
    ['/'],
    RedirectService::sourceVariants('/')
);
check(
    'sourceVariants(): file-like path (no trailing slash by construction) — one form only',
    ['/roofing.html'],
    RedirectService::sourceVariants('/roofing.html')
);
check(
    'sourceVariants(): nested path — both slash forms, slash form first',
    ['/a/b/', '/a/b'],
    RedirectService::sourceVariants('/a/b/')
);

check(
    'legacyUrlHadQuery(): URL with a query string — true',
    true,
    RedirectService::legacyUrlHadQuery('https://old-site.example.com/x?a=1')
);
check(
    'legacyUrlHadQuery(): URL with no query string — false',
    false,
    RedirectService::legacyUrlHadQuery('https://old-site.example.com/x')
);
check(
    'legacyUrlHadQuery(): fragment only, no query — false',
    false,
    RedirectService::legacyUrlHadQuery('https://old-site.example.com/x#frag')
);

check(
    'entryUriToPath(): "__home__" — root',
    '/',
    RedirectService::entryUriToPath('__home__')
);
check(
    'entryUriToPath(): empty string — root',
    '/',
    RedirectService::entryUriToPath('')
);
check(
    'entryUriToPath(): plain uri gets leading AND trailing slash',
    '/services/roofing/',
    RedirectService::entryUriToPath('services/roofing')
);
check(
    'entryUriToPath(): already-slashed uri stays canonical',
    '/services/roofing/',
    RedirectService::entryUriToPath('/services/roofing/')
);

// -----------------------------------------------------------------------------
// StructureOrder::insertBeforeId() — ContentIQ sibling-order positioning.
// -----------------------------------------------------------------------------
echo "\nStructureOrder — insertBeforeId()\n";

require __DIR__ . '/../src/helpers/StructureOrder.php';

use matrixcreate\contentiqimporter\helpers\StructureOrder;

check(
    'insertBeforeId(): empty siblings — append (null)',
    null,
    StructureOrder::insertBeforeId([], sortOrder: 5, pageId: 100)
);

check(
    'insertBeforeId(): all siblings sort lower — append (null)',
    null,
    StructureOrder::insertBeforeId(
        siblings: [
            ['id' => 1, 'sortOrder' => 1, 'pageId' => 10],
            ['id' => 2, 'sortOrder' => 2, 'pageId' => 20],
        ],
        sortOrder: 5,
        pageId: 100
    )
);

check(
    'insertBeforeId(): first sibling that sorts higher wins',
    2,
    StructureOrder::insertBeforeId(
        siblings: [
            ['id' => 1, 'sortOrder' => 1, 'pageId' => 10],
            ['id' => 2, 'sortOrder' => 5, 'pageId' => 20],
            ['id' => 3, 'sortOrder' => 9, 'pageId' => 30],
        ],
        sortOrder: 3,
        pageId: 100
    )
);

check(
    'insertBeforeId(): tie on sortOrder, sibling pageId higher — sorts after target',
    null,
    StructureOrder::insertBeforeId(
        siblings: [['id' => 1, 'sortOrder' => 5, 'pageId' => 50]],
        sortOrder: 5,
        pageId: 100
    )
);

check(
    'insertBeforeId(): tie on sortOrder, sibling pageId lower — sorts before target',
    1,
    StructureOrder::insertBeforeId(
        siblings: [['id' => 1, 'sortOrder' => 5, 'pageId' => 150]],
        sortOrder: 5,
        pageId: 100
    )
);

check(
    'insertBeforeId(): null-sortOrder sibling ignored even when it sits between candidates',
    3,
    StructureOrder::insertBeforeId(
        siblings: [
            ['id' => 1, 'sortOrder' => 1, 'pageId' => 10],
            ['id' => 2, 'sortOrder' => null, 'pageId' => null],
            ['id' => 3, 'sortOrder' => 9, 'pageId' => 30],
        ],
        sortOrder: 5,
        pageId: 100
    )
);

check(
    'insertBeforeId(): target lower than every sibling — first sibling id',
    1,
    StructureOrder::insertBeforeId(
        siblings: [
            ['id' => 1, 'sortOrder' => 5, 'pageId' => 50],
            ['id' => 2, 'sortOrder' => 9, 'pageId' => 90],
        ],
        sortOrder: 1,
        pageId: 10
    )
);

// -----------------------------------------------------------------------------
// SyncPlanner::plan() — batched sync pipeline, W1 (pure planning step).
// -----------------------------------------------------------------------------
echo "\nSyncPlanner — plan()\n";

require __DIR__ . '/../src/services/SyncPlanner.php';

use matrixcreate\contentiqimporter\services\SyncPlanner;

$planner = new SyncPlanner();

$batchEnvelope = [
    'pages' => [
        ['document' => ['id' => 1, 'slug' => '', 'parent_slug' => null, 'depth' => 0, 'is_homepage' => true, 'content_type' => null]],
        ['document' => ['id' => 2, 'slug' => 'about', 'parent_slug' => '', 'depth' => 1, 'is_homepage' => false, 'content_type' => null]],
        ['document' => ['id' => 3, 'slug' => 'team', 'parent_slug' => 'about', 'depth' => 2, 'is_homepage' => false, 'content_type' => 'collection']],
    ],
    'globals'   => ['company' => ['name' => 'Acme']],
    'pulled_at' => '2026-09-21T10:00:00Z',
];

$batchPlan = $planner->plan($batchEnvelope);

check('plan(): batch envelope — shape', 'batch', $batchPlan['shape']);
check('plan(): batch envelope — 3 planned pages', 3, count($batchPlan['pages']));

check(
    'plan(): batch envelope — position/slug/parent_slug/depth/is_homepage in export order',
    [
        ['position' => 0, 'slug' => '',      'parent_slug' => null,    'depth' => 0, 'is_homepage' => true],
        ['position' => 1, 'slug' => 'about', 'parent_slug' => '',      'depth' => 1, 'is_homepage' => false],
        ['position' => 2, 'slug' => 'team',  'parent_slug' => 'about', 'depth' => 2, 'is_homepage' => false],
    ],
    array_map(
        fn(array $p) => [
            'position'    => $p['position'],
            'slug'        => $p['slug'],
            'parent_slug' => $p['parent_slug'],
            'depth'       => $p['depth'],
            'is_homepage' => $p['is_homepage'],
        ],
        $batchPlan['pages']
    )
);

check(
    'plan(): batch envelope — contentiq_page_id/content_type carried through from document',
    [1, null, 2, null, 3, 'collection'],
    [
        $batchPlan['pages'][0]['contentiq_page_id'], $batchPlan['pages'][0]['content_type'],
        $batchPlan['pages'][1]['contentiq_page_id'], $batchPlan['pages'][1]['content_type'],
        $batchPlan['pages'][2]['contentiq_page_id'], $batchPlan['pages'][2]['content_type'],
    ]
);

check('plan(): batch envelope — blank slug on the homepage is not malformed', 'pending', $batchPlan['pages'][0]['status']);
check('plan(): batch envelope — payload preserved untouched for a pending page', $batchEnvelope['pages'][1], $batchPlan['pages'][1]['payload']);
check('plan(): batch envelope — globals passed through untouched', ['company' => ['name' => 'Acme']], $batchPlan['globals']);
check('plan(): batch envelope — state.homepageSlug seeded from the is_homepage page', '', $batchPlan['state']['homepageSlug']);
check('plan(): batch envelope — state.pulledAt seeded from pulled_at', '2026-09-21T10:00:00Z', $batchPlan['state']['pulledAt']);

$dupEnvelope = [
    'pages' => [
        ['document' => ['id' => 10, 'slug' => 'services', 'is_homepage' => false]],
        ['document' => ['id' => 11, 'slug' => 'services', 'is_homepage' => false]],
        ['document' => ['id' => 12, 'slug' => 'services', 'is_homepage' => false]],
    ],
];

$dupPlan = $planner->plan($dupEnvelope);

check(
    'plan(): duplicate slug flagged on the 2nd and later occurrence only, first stays false',
    [false, true, true],
    array_map(fn(array $p) => $p['duplicate_slug'], $dupPlan['pages'])
);

$singleEnvelope = ['document' => ['id' => 5, 'slug' => 'contact', 'is_homepage' => false]];
$singlePlan     = $planner->plan($singleEnvelope);

check('plan(): single-page envelope — shape', 'single', $singlePlan['shape']);
check('plan(): single-page envelope — 1 planned page', 1, count($singlePlan['pages']));
check('plan(): single-page envelope — slug carried through', 'contact', $singlePlan['pages'][0]['slug']);
check('plan(): single-page envelope — globals absent is null, not an empty array', null, $singlePlan['globals']);
check('plan(): single-page envelope — state.homepageSlug is null when no page is_homepage', null, $singlePlan['state']['homepageSlug']);

$exportedAtEnvelope = ['document' => ['id' => 6, 'slug' => 'x', 'is_homepage' => false], 'exported_at' => '2026-01-01T00:00:00Z'];
$exportedAtPlan     = $planner->plan($exportedAtEnvelope);

check('plan(): state.pulledAt falls back to exported_at when pulled_at is absent', '2026-01-01T00:00:00Z', $exportedAtPlan['state']['pulledAt']);

$malformedEnvelope = [
    'pages' => [
        ['document' => ['id' => 1, 'slug' => 'home', 'is_homepage' => true]],
        'not-an-object',
        ['document' => ['id' => 2, 'slug' => 'contact']],
    ],
];

$malformedPlan = $planner->plan($malformedEnvelope);

check('plan(): non-array page entry — skippedMalformed count', 1, $malformedPlan['skippedMalformed']);
check('plan(): non-array page entry — planned status skipped_malformed', 'skipped_malformed', $malformedPlan['pages'][1]['status']);
check('plan(): non-array page entry — payload null', null, $malformedPlan['pages'][1]['payload']);
check('plan(): non-array page entry — one warning recorded', 1, count($malformedPlan['warnings']));

$missingSlugEnvelope = [
    'pages' => [
        ['document' => ['id' => 1, 'slug' => '', 'is_homepage' => false]],
    ],
];

$missingSlugPlan = $planner->plan($missingSlugEnvelope);

check('plan(): missing document.slug (non-homepage) — planned status skipped_malformed', 'skipped_malformed', $missingSlugPlan['pages'][0]['status']);
check('plan(): missing document.slug — skippedMalformed count', 1, $missingSlugPlan['skippedMalformed']);
check('plan(): missing document.slug — one warning recorded', 1, count($missingSlugPlan['warnings']));

// -----------------------------------------------------------------------------
// Slice 3 — empty per-page asset folders (`folders[]` on the wire).
// _ensurePageFolders() creates a Craft sub-folder for every {name, sort_order}
// in `folders`, sitemap strategy + real run only, counting only folders that
// did not already exist. ImageImportService::resolveFolderByPath() is stubbed:
// $dryRun=true is the read-only existence probe, $dryRun=false the creating
// call. Sanitising uses the stand-in craft\helpers\Assets (lowercase +
// hyphens), NOT Craft's real prepareAssetName() — so real-sanitiser parity is
// untested here (it is the same AssetFolderPath::withSubfolder() the asset
// filing uses, covered above).
// -----------------------------------------------------------------------------
echo "\nImportService — _ensurePageFolders() empty page folders (Slice 3)\n";

require_once __DIR__ . '/fixtures/assets-helper-stub.php';

$folderImages = new class {
    /** @var string[] Paths that "already exist". */
    public array $existing = [];
    /** @var string[] Paths created by a non-dry-run call. */
    public array $created = [];
    public int $dryProbes = 0;

    public function resolveFolderByPath(string $path, bool $dryRun)
    {
        if ($dryRun) {
            $this->dryProbes++;

            return in_array($path, $this->existing, true) ? new \stdClass() : null;
        }

        $this->created[] = $path;

        return new \stdClass();
    }
};
$folderPlugin = new class {
    public $images;
};
$folderPlugin->images = $folderImages;
\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = $folderPlugin;

$runEnsure = function(array $data, bool $isSitemap, bool $dryRun, array $existing = []) use ($importService, $folderImages) {
    $folderImages->existing  = $existing;
    $folderImages->created   = [];
    $folderImages->dryProbes = 0;
    $result = ['folders' => ['created' => 0], 'warnings' => []];
    callPrivate($importService, '_ensurePageFolders', [
        $data,
        ['pageFolder' => 'contentiq/isle-of-wight', 'isSitemap' => $isSitemap, 'documentsReady' => true, 'warnings' => []],
        $dryRun,
        &$result,
    ]);

    return $result;
};

$threeFolders = ['folders' => [
    ['name' => 'Hero', 'sort_order' => 0],
    ['name' => 'Gallery', 'sort_order' => 1],
    ['name' => 'Lunch Menu', 'sort_order' => 2],
]];

$r = $runEnsure($threeFolders, true, false);
check('sitemap + real run: 3 names create 3 folders', 3, $r['folders']['created']);
check('sitemap + real run: folders at page path + sanitised name', ['contentiq/isle-of-wight/hero', 'contentiq/isle-of-wight/gallery', 'contentiq/isle-of-wight/lunch-menu'], $folderImages->created);

$r = $runEnsure($threeFolders, true, false, ['contentiq/isle-of-wight/gallery']);
check('existing folder is skipped and not counted', 2, $r['folders']['created']);
check('existing folder is not re-ensured', ['contentiq/isle-of-wight/hero', 'contentiq/isle-of-wight/lunch-menu'], $folderImages->created);

$r = $runEnsure($threeFolders, true, true);
check('dry run: nothing created', [0, []], [$r['folders']['created'], $folderImages->created]);
check('dry run: no volume call at all', 0, $folderImages->dryProbes);

$r = $runEnsure($threeFolders, false, false);
check('flat strategy: nothing created, nothing touched', [0, [], 0], [$r['folders']['created'], $folderImages->created, $folderImages->dryProbes]);

$r = $runEnsure(['assets' => []], true, false);
check('absent folders key (older ContentiQ) is a no-op', [0, [], 0], [$r['folders']['created'], $folderImages->created, $folderImages->dryProbes]);

$r = $runEnsure(['folders' => 'nope'], true, false);
check('non-array folders value is a no-op', 0, $r['folders']['created']);

$r = $runEnsure(['folders' => [['name' => '***', 'sort_order' => 0], ['name' => '', 'sort_order' => 1], ['name' => null], 'junk', ['name' => 'Ok']]], true, false);
check('names sanitising to empty / blank / non-string are skipped', ['contentiq/isle-of-wight/ok'], $folderImages->created);

$r = $runEnsure(['folders' => [['name' => 'Gallery'], ['name' => 'gallery'], ['name' => 'GALLERY!']]], true, false);
check('names that sanitise identically create one folder', [1, ['contentiq/isle-of-wight/gallery']], [$r['folders']['created'], $folderImages->created]);

\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = $previousPlugin;

// -----------------------------------------------------------------------------
echo "\nMatrixBuilder — Text & Media media_type (image | backgroundImage | video)\n";

$tmImages = new class {
    public array $calls = [];
    public bool $fail = false;
    public function claimFailureReport(array $file): bool { return true; }
    public function forgetFailureReports(): void {}
    public function importFromField($value, $dryRun)
    {
        $this->calls[] = $value['key'] ?? $value['url'];
        if ($this->fail) {
            return null;
        }
        return ['id' => 100 + count($this->calls), 'filename' => basename((string)$value['url']), 'reused' => false];
    }
};
$tmPlugin = new class {
    public $nodes;
    public $images;
    public $imports;
};
$tmPlugin->nodes   = $fakePlugin->nodes;
$tmPlugin->images  = $tmImages;
$tmPlugin->imports = $fakeImports;
$previousTmPlugin  = \matrixcreate\contentiqimporter\ContentIQImporter::$plugin;
\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = $tmPlugin;

/**
 * Builds one text_and_media block; $handles lists the field handles the
 * (faked) starter layout has: 'textAndMediaBlock:videoBlock' style keys.
 */
$buildTm = static function(array $fields, array $handles = ['textAndMediaBlock:videoBlock', 'textAndMediaBlock:videoBlock:videoSource', 'textAndMediaBlock:videoBlock:videoUrl', 'textAndMediaBlock:videoBlock:videoAsset', 'textAndMediaBlock:videoBlock:alternativePosterImage']) use ($tmImages): array {
    $tmImages->calls = [];
    $builder = new \matrixcreate\contentiqimporter\services\MatrixBuilder();
    $builder->prepare(['blockOverrides' => []]);
    $builder->entryTypeFieldProbe = static function(string $type, string $handle) use ($handles): bool {
        // Nested probes arrive as ("textAndMediaBlock:videoBlock", "videoSource").
        return in_array("{$type}:{$handle}", $handles, true);
    };
    $res = $builder->build([['type' => 'text_and_media', 'fields' => $fields]]);
    $inner = array_values($res['matrixData'][array_key_first($res['matrixData'])]['fields']['textAndMediaBlocks'] ?? []);

    return ['inner' => $inner[0]['fields'] ?? [], 'warnings' => $res['warnings'] ?? []];
};

$img = ['key' => 'p/a.jpg', 'url' => 'https://x.test/a.jpg', 'alt' => '', 'credit' => '', 'caption' => ''];
$mob = ['key' => 'p/m.jpg', 'url' => 'https://x.test/m.jpg'];

$r = $buildTm(['media_type' => 'image', 'layout' => 'image_left', 'image' => $img]);
check('media_type image: mediaType image + image set', ['image', [101]], [$r['inner']['mediaType'] ?? null, $r['inner']['image'] ?? null]);

$r = $buildTm(['media_type' => 'backgroundImage', 'layout' => 'background', 'image' => $img, 'mobile_image' => $mob]);
check('media_type backgroundImage: desktop + mobile routed', ['backgroundImage', [101], [102]], [$r['inner']['mediaType'] ?? null, $r['inner']['desktopBackgroundImage'] ?? null, $r['inner']['mobileBackgroundImage'] ?? null]);

$r = $buildTm(['media_type' => 'backgroundImage', 'layout' => 'background', 'image' => $img]);
check('backgroundImage without mobile: mobile falls back to desktop', [[101], [101]], [$r['inner']['desktopBackgroundImage'] ?? null, $r['inner']['mobileBackgroundImage'] ?? null]);

$r = $buildTm(['layout' => 'background', 'image' => $img]);
check('legacy: absent media_type + layout background => backgroundImage', 'backgroundImage', $r['inner']['mediaType'] ?? null);

$r = $buildTm(['layout' => 'image_right', 'image' => $img]);
check('legacy: absent media_type + image_right => image', 'image', $r['inner']['mediaType'] ?? null);

$r = $buildTm(['media_type' => 'bogus', 'layout' => 'image_right', 'image' => $img]);
check('garbage media_type falls back to layout rule (image)', 'image', $r['inner']['mediaType'] ?? null);

$tmLayoutRes = (function() use ($buildTm, $img) {
    $builder = new \matrixcreate\contentiqimporter\services\MatrixBuilder();
    $builder->prepare(['blockOverrides' => []]);
    $res = $builder->build([['type' => 'text_and_media', 'fields' => ['media_type' => 'backgroundImage', 'layout' => 'background', 'image' => $img]]]);
    return $res['matrixData'][array_key_first($res['matrixData'])]['fields']['blockLayout'] ?? null;
})();
check("legacy shadow layout 'background' keeps outer blockLayout at text-left", 'text-left', $tmLayoutRes);

$r = $buildTm(['media_type' => 'video', 'layout' => 'image_right', 'image' => null, 'video' => ['source' => 'streaming', 'asset' => null, 'url' => 'https://youtu.be/abc']]);
check('video streaming: value shape', ['video', ['fields' => ['videoSource' => 'streaming', 'videoUrl' => 'https://youtu.be/abc']]], [$r['inner']['mediaType'] ?? null, $r['inner']['videoBlock'] ?? null]);
check('video streaming: no asset import, no warnings', [[], []], [$tmImages->calls, $r['warnings']]);

$vid = ['key' => 'p/clip.mp4', 'url' => 'https://x.test/clip.mp4', 'mime' => 'video/mp4', 'filename' => 'clip.mp4'];
$r = $buildTm(['media_type' => 'video', 'image' => null, 'video' => ['source' => 'asset', 'asset' => $vid, 'url' => null]]);
check('video asset: value shape', ['video', ['fields' => ['videoSource' => 'asset', 'videoAsset' => [101]]]], [$r['inner']['mediaType'] ?? null, $r['inner']['videoBlock'] ?? null]);
check('video asset: imported via ImageImportService, no warnings', [['p/clip.mp4'], []], [$tmImages->calls, $r['warnings']]);

$tmImages->fail = true;
$r = $buildTm(['media_type' => 'video', 'image' => null, 'video' => ['source' => 'asset', 'asset' => $vid, 'url' => null]]);
check('video asset import null: videoAsset empty + page-report warning', [[], 1], [$r['inner']['videoBlock']['fields']['videoAsset'] ?? 'MISSING', count($r['warnings'])]);
$tmImages->fail = false;

$r = $buildTm(['media_type' => 'video', 'image' => null, 'video' => ['source' => 'streaming', 'asset' => null, 'url' => '']]);
check('empty streaming video: mediaType video kept + warning', ['video', 1], [$r['inner']['mediaType'] ?? null, count($r['warnings'])]);

$r = $buildTm(['media_type' => 'video', 'image' => null, 'video' => ['source' => 'streaming', 'url' => 'javascript:alert(1)']]);
check('non-http streaming URL is not written + warning', [false, 1], [isset($r['inner']['videoBlock']['fields']['videoUrl']), count($r['warnings'])]);

$r = $buildTm(['media_type' => 'video', 'image' => null, 'video' => null]);
check('null video object: mediaType video + warning, nothing fatal', ['video', 1], [$r['inner']['mediaType'] ?? null, count($r['warnings'])]);

$r = $buildTm(['media_type' => 'video', 'image' => null, 'video' => ['source' => 'streaming', 'url' => 'https://vimeo.com/1']], []);
check('missing videoBlock handle: falls back to image + warning', ['image', false, 1], [$r['inner']['mediaType'] ?? null, isset($r['inner']['videoBlock']), count($r['warnings'])]);

$r = $buildTm(['media_type' => 'video', 'image' => null, 'video' => ['source' => 'asset', 'asset' => $vid]], ['textAndMediaBlock:videoBlock', 'textAndMediaBlock:videoBlock:videoSource', 'textAndMediaBlock:videoBlock:videoUrl']);
check('missing videoAsset handle: skipped, image fallback + warning, no import', ['image', 1, []], [$r['inner']['mediaType'] ?? null, count($r['warnings']), $tmImages->calls]);

$r = $buildTm(['media_type' => 'video', 'image' => null, 'video' => ['source' => 'streaming', 'url' => 'https://vimeo.com/1']], ['textAndMediaBlock:videoBlock', 'textAndMediaBlock:videoBlock:videoUrl']);
check('missing videoSource handle (streaming): URL still written + warning', [['fields' => ['videoUrl' => 'https://vimeo.com/1']], 1], [$r['inner']['videoBlock'] ?? null, count($r['warnings'])]);

$poster = ['key' => 'p/poster.jpg', 'url' => 'https://x.test/poster.jpg', 'alt' => 'Poster', 'credit' => '', 'caption' => ''];
$empty  = ['key' => '', 'url' => '', 'alt' => '', 'credit' => '', 'caption' => ''];

$r = $buildTm(['media_type' => 'video', 'image' => null, 'video' => ['source' => 'streaming', 'url' => 'https://youtu.be/abc', 'poster' => $poster]]);
check('video streaming + poster: alternativePosterImage written', [['fields' => ['videoSource' => 'streaming', 'videoUrl' => 'https://youtu.be/abc', 'alternativePosterImage' => [101]]], []], [$r['inner']['videoBlock'] ?? null, $r['warnings']]);

$r = $buildTm(['media_type' => 'video', 'image' => null, 'video' => ['source' => 'asset', 'asset' => $vid, 'poster' => $poster]]);
check('video asset + poster: both imported, poster id second', [['fields' => ['videoSource' => 'asset', 'videoAsset' => [101], 'alternativePosterImage' => [102]]], ['p/clip.mp4', 'p/poster.jpg']], [$r['inner']['videoBlock'] ?? null, $tmImages->calls]);

$r = $buildTm(['media_type' => 'video', 'image' => null, 'video' => ['source' => 'streaming', 'url' => 'https://youtu.be/abc', 'poster' => $empty]]);
check('empty-shape poster: key absent, no import, no warning', [false, [], []], [isset($r['inner']['videoBlock']['fields']['alternativePosterImage']), $tmImages->calls, $r['warnings']]);

$r = $buildTm(['media_type' => 'video', 'image' => null, 'video' => ['source' => 'streaming', 'url' => 'https://youtu.be/abc', 'poster' => $poster]], ['textAndMediaBlock:videoBlock', 'textAndMediaBlock:videoBlock:videoSource', 'textAndMediaBlock:videoBlock:videoUrl']);
check('missing alternativePosterImage handle: warning, rest of video written', [['fields' => ['videoSource' => 'streaming', 'videoUrl' => 'https://youtu.be/abc']], 1, []], [$r['inner']['videoBlock'] ?? null, count($r['warnings']), $tmImages->calls]);

\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = $previousTmPlugin;

// -----------------------------------------------------------------------------
// Schema 1.7.0 asset links (F1c-4): link marks, buttons and linked_assets[].
// -----------------------------------------------------------------------------
echo "\nAsset links — schema 1.7.0\n";


require_once __DIR__ . '/../src/helpers/LinkHelper.php';

$alRenderer = new \matrixcreate\contentiqimporter\services\NodesRenderer();

// A recording images double that knows keepInPlace (linked_assets[] path).
$alImages = new class {
    public array $calls = [];

    public function claimFailureReport(array $file): bool { return true; }
    public function forgetFailureReports(): void {}
    public function importFromField($item, $dryRun = false, $folderPathOverride = null, $maxBytes = null, $keepInPlace = false)
    {
        $this->calls[] = ['method' => 'importFromField', 'key' => $item['key'], 'keepInPlace' => $keepInPlace, 'folder' => $folderPathOverride];

        return ['id' => $dryRun ? null : 500, 'filename' => 'x.jpg', 'reused' => true, 'relocated' => false];
    }

    public function importFile($item, $dryRun = false, $folderPathOverride = null, $keepInPlace = false)
    {
        $this->calls[] = ['method' => 'importFile', 'key' => $item['key'], 'keepInPlace' => $keepInPlace, 'folder' => $folderPathOverride];

        return ['id' => $dryRun ? null : 600, 'filename' => 'x.pdf', 'reused' => false, 'relocated' => false];
    }
};

$alPlugin         = new class {
    public $nodes;
    public $images;
    public $matrixBuilder;
};
$alPlugin->nodes  = $alRenderer;
$alPlugin->images = $alImages;
// No labelContent field in this fixture (the button-label write asks the builder).
$alPlugin->matrixBuilder = new \matrixcreate\contentiqimporter\services\MatrixBuilder();
$alPlugin->matrixBuilder->entryTypeFieldProbe = static fn(string $t, string $h): bool => false;
$previousAlPlugin = \matrixcreate\contentiqimporter\ContentIQImporter::$plugin;
\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = $alPlugin;

$alRenderer->setAssetKeys(['p/1/guide.pdf' => 77]);

$alLink = static fn(string $text, array $attrs): array => ['type' => 'text', 'text' => $text, 'marks' => [['type' => 'link', 'attrs' => $attrs]]];
$alAsset = ['asset' => 'p/1/guide.pdf', 'href' => 'https://old.test/guide.pdf'];
$alAnchor = '<a href="{asset:77:url}">Guide</a>';

check('top-level body (renderDocument): asset link → {asset:ID:url}, not run through safeHref', '<p>' . $alAnchor . '</p>', $alRenderer->renderDocument([['type' => 'paragraph', 'content' => [$alLink('Guide', $alAsset)]]]));
check('asset link with no href key resolves too', '<p>' . $alAnchor . '</p>', $alRenderer->renderDocument([['type' => 'paragraph', 'content' => [$alLink('Guide', ['asset' => 'p/1/guide.pdf'])]]]));
check('renderDocument list: asset link resolves', '<ul><li>' . $alAnchor . '</li></ul>', $alRenderer->renderDocument([['type' => 'bulletList', 'content' => [['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => [$alLink('Guide', $alAsset)]]]]]]]));
check(
    'renderDocument table cell: asset link resolves',
    '<table><tbody><tr><td>' . $alAnchor . '</td></tr></tbody></table>',
    $alRenderer->renderDocument([['type' => 'table', 'content' => [['type' => 'tableRow', 'content' => [['type' => 'tableCell', 'content' => [['type' => 'paragraph', 'content' => [$alLink('Guide', $alAsset)]]]]]]]]]),
);
check('renderDocument blockquote: asset link resolves', '<blockquote><p>' . $alAnchor . '</p></blockquote>', $alRenderer->renderDocument([['type' => 'blockquote', 'content' => [['type' => 'paragraph', 'content' => [$alLink('Guide', $alAsset)]]]]]));
check('render() paragraph: asset link resolves', '<p>' . $alAnchor . '</p>', $alRenderer->render([['type' => 'paragraph', 'content' => [$alLink('Guide', $alAsset)]]]));
check('render() list (itemContents): asset link resolves', '<ul><li>' . $alAnchor . '</li></ul>', $alRenderer->render([['type' => 'list', 'items' => ['Guide'], 'itemContents' => [[$alLink('Guide', $alAsset)]]]]));
check(
    'render() table (cellContents): asset link resolves',
    '<table><tbody><tr><td>' . $alAnchor . '</td></tr></tbody></table>',
    $alRenderer->render([['type' => 'table', 'tableRows' => [['cells' => ['Guide'], 'cellContents' => [[$alLink('Guide', $alAsset)]]]]]]),
);
check('renderInlineContent: asset link resolves', $alAnchor, $alRenderer->renderInlineContent([$alLink('Guide', $alAsset)]));
check('renderSegmented html run: asset link resolves', [['html' => '<p>' . $alAnchor . '</p>']], $alRenderer->renderSegmented([['type' => 'paragraph', 'content' => [$alLink('Guide', $alAsset)]]]));

// Through a Matrix block (MatrixBuilder 'text' block).
$alBuilder = new \matrixcreate\contentiqimporter\services\MatrixBuilder();
$alBuilder->prepare(['blockOverrides' => []]);
$alBuilder->entryTypeFieldProbe = static fn(string $entryType, string $handle): bool => $entryType === 'text' && $handle === 'richText';
$alBuilt = $alBuilder->build([['type' => 'text', 'id' => 'b1', 'fields' => ['columns' => 'singleColumn', 'nodes' => [['type' => 'paragraph', 'content' => [$alLink('Guide', $alAsset)]]]]]]);
check('Matrix text block: richText carries {asset:ID:url}', '<p>' . $alAnchor . '</p>', $alBuilt['matrixData']['new1']['fields']['richText'] ?? null);

// Stale-map guard: importPage()/_importCollectionChild() clear the map first,
// even when they return early (here: a page with no usable document).
$alRenderer->setAssetKeys(['stale/key' => 9]);
callPrivate($importService, 'importPage', [[]]);
check('importPage clears a stale asset map on entry', null, $alRenderer->assetIdForKey('stale/key'));
$alRenderer->setAssetKeys(['stale/key' => 9]);
try {
    callPrivate($importService, '_importCollectionChild', [[], 'x', [], true, ['warnings' => [], 'slug' => '', 'title' => '']]);
} catch (\Throwable $e) {
}
check('_importCollectionChild clears a stale asset map on entry', null, $alRenderer->assetIdForKey('stale/key'));
$alRenderer->setAssetKeys(['p/1/guide.pdf' => 77]);

// Unresolved / dry run fall back.
check('unresolved asset key falls back to the href', '<a href="https://old.test/x.pdf">Guide</a>', $alRenderer->renderInlineContent([$alLink('Guide', ['asset' => 'p/1/unknown.pdf', 'href' => 'https://old.test/x.pdf'])]));
check('unresolved asset key and no href → plain text, no anchor', 'Guide', $alRenderer->renderInlineContent([$alLink('Guide', ['asset' => 'p/1/unknown.pdf'])]));
check('unresolved fallback href still goes through safeHref', '<a href="#">Guide</a>', $alRenderer->renderInlineContent([$alLink('Guide', ['asset' => 'p/1/unknown.pdf', 'href' => 'javascript:alert(1)'])]));
check('link without asset is unchanged', '<a href="https://a.test/">Guide</a>', $alRenderer->renderInlineContent([$alLink('Guide', ['href' => 'https://a.test/'])]));
$alRenderer->setAssetKeys([]);
check('dry run (empty map): asset link falls back to the href', '<a href="https://old.test/guide.pdf">Guide</a>', $alRenderer->renderInlineContent([$alLink('Guide', $alAsset)]));
check('dry run (empty map): no href → plain text', 'Guide', $alRenderer->renderInlineContent([$alLink('Guide', ['asset' => 'p/1/guide.pdf'])]));
$alRenderer->setAssetKeys(['p/1/guide.pdf' => 77]);

// Inline rich-text buttons.
check('inline ctaButton with resolved asset → {asset:ID:url} href', '<p><a href="{asset:77:url}" class="btn btn-primary not-prose">Get it</a></p>', $alRenderer->render([['type' => 'ctaButton', 'label' => 'Get it', 'url' => null, 'asset' => 'p/1/guide.pdf']]));
check('inline ctaButton with no asset keeps its url', '<p><a href="/x" class="btn btn-primary not-prose">Get it</a></p>', $alRenderer->render([['type' => 'ctaButton', 'label' => 'Get it', 'url' => '/x']]));
check('renderSegmented carries asset on a button, only when set', [['buttons' => [['label' => 'Get it', 'url' => '', 'target' => null, 'asset' => 'p/1/guide.pdf']]]], $alRenderer->renderSegmented([['type' => 'ctaButton', 'label' => 'Get it', 'url' => null, 'asset' => 'p/1/guide.pdf']]));
check('renderSegmented: no-asset button shape unchanged', [['buttons' => [['label' => 'Go', 'url' => '/x', 'target' => null]]]], $alRenderer->renderSegmented([['type' => 'ctaButton', 'label' => 'Go', 'url' => '/x']]));

// Hyper buttons.
$alAssetLink = [
    'type'      => 'verbb\\hyper\\links\\Asset',
    'handle'    => 'default-verbb-hyper-links-asset',
    'linkValue' => [77],
    'linkText'  => 'Get it',
    'linkClass' => 'btn btn-primary',
    'newWindow' => false,
];
$alMatrix = callPrivate($alBuilder, '_buildActionButtonsMatrix', [[['type' => 'ctaButton', 'label' => 'Get it', 'url' => null, 'asset' => 'p/1/guide.pdf']]]);
check('MatrixBuilder button with a resolved asset → Hyper Asset link', [$alAssetLink], $alMatrix['new1']['fields']['actionButton'] ?? null);
$alMatrix = callPrivate($alBuilder, '_buildActionButtonsMatrix', [[['type' => 'ctaButton', 'label' => 'Get it', 'url' => '/x']]]);
check('MatrixBuilder button without asset stays a Url link', 'verbb\\hyper\\links\\Url', $alMatrix['new1']['fields']['actionButton'][0]['type'] ?? null);
$alMatrix = callPrivate($alBuilder, '_buildActionButtonsMatrix', [[['type' => 'ctaButton', 'label' => 'Get it', 'url' => null, 'asset' => 'p/1/unknown.pdf']]]);
check('MatrixBuilder button with an unresolved asset keeps the Url link (inert placeholder)', ['verbb\\hyper\\links\\Url', 'https://'], [$alMatrix['new1']['fields']['actionButton'][0]['type'] ?? null, $alMatrix['new1']['fields']['actionButton'][0]['linkValue'] ?? null]);
check('asset-only button (no label, no url) is not skipped', true, isset(callPrivate($alBuilder, '_buildActionButtonsMatrix', [[['type' => 'ctaButton', 'label' => '', 'url' => null, 'asset' => 'p/1/guide.pdf']]])['new1']));
$alHyper = callPrivate($alBuilder, '_handleHyperButton', ['hyperButton', ['label' => 'Get it', 'url' => null, 'target' => null, 'asset' => 'p/1/guide.pdf']]);
check('block button (hyperButton handle) with asset → Hyper Asset link', [$alAssetLink], $alHyper['hyperButton'] ?? null);
$alHyper = callPrivate($alBuilder, '_handleStandaloneCardLink', ['cardLink', ['label' => 'Get it', 'url' => null, 'asset' => 'p/1/guide.pdf']]);
check('card button with asset → Hyper Asset link', [$alAssetLink], $alHyper['cardLink'] ?? null);
check('ImportService CTA/hero buttons with asset → Hyper Asset link', [$alAssetLink], callPrivate($importService, '_buildActionButtons', [[['label' => 'Get it', 'url' => null, 'asset' => 'p/1/guide.pdf']]])['new1']['fields']['actionButton'] ?? null);
check('ImportService buttons without asset stay Url links', 'verbb\\hyper\\links\\Url', callPrivate($importService, '_buildActionButtons', [[['label' => 'Go', 'url' => '/x']]])['new1']['fields']['actionButton'][0]['type'] ?? null);
check('LinkHelper::hyperAssetLink honours target _blank', true, \matrixcreate\contentiqimporter\helpers\LinkHelper::hyperAssetLink('x', 5, '_blank')['newWindow']);

// linked_assets[] import.
$alData    = [
    'assets'        => [],
    'files'         => [],
    'linked_assets' => [
        ['key' => 'p/1/guide.pdf', 'url' => 'https://x.test/guide.pdf', 'filename' => 'guide.pdf', 'mime' => 'application/pdf', 'folder' => 'Somewhere'],
        ['key' => 'p/1/pic.jpg', 'url' => 'https://x.test/pic.jpg', 'filename' => 'pic.jpg', 'mime' => 'image/jpeg', 'folder' => null],
    ],
];
$alTargets = ['pageFolder' => 'contentiq/home', 'isSitemap' => true, 'documentsReady' => true, 'warnings' => []];
$alResult  = callPrivate($importService, '_importPageAssets', [$alData, $alTargets, false]);
check('linked_assets[]: non-image → importFile, image → importFromField, both keepInPlace', [['importFile', true], ['importFromField', true]], array_map(fn($c) => [$c['method'], $c['keepInPlace']], $alImages->calls));
check('linked_assets[]: item folder is ignored (no folderPathOverride)', [null, null], array_column($alImages->calls, 'folder'));
check('linked_assets[]: ids join the key map', ['p/1/guide.pdf' => 600, 'p/1/pic.jpg' => 500], $alResult['assetIds']);
check('linked_assets[]: counted separately, files[] untouched', [['created' => 1, 'reused' => 1, 'relocated' => 0, 'failed' => 0], ['created' => 0, 'reused' => 0, 'relocated' => 0, 'failed' => 0]], [$alResult['linkedAssets'], $alResult['pageFiles']]);

$alImages->calls = [];
$alResult = callPrivate($importService, '_importPageAssets', [$alData, $alTargets, true]);
check('linked_assets[] dry run: no ids, nothing mapped, no warnings', [[], []], [$alResult['assetIds'], $alResult['warnings']]);

$alResult = callPrivate($importService, '_importPageAssets', [['linked_assets' => [['key' => 'k', 'url' => 'https://x.test/a.pdf', 'mime' => 'application/pdf']]], ['pageFolder' => 'c', 'isSitemap' => false, 'documentsReady' => false, 'warnings' => ['Documents volume missing']], false]);
check('linked_assets[]: documents volume unavailable → failed, no import attempted', [1, ['Documents volume missing']], [$alResult['linkedAssets']['failed'], $alResult['warnings']]);

$alResult = callPrivate($importService, '_importPageAssets', [['files' => [['key' => 'f1', 'url' => 'https://x.test/f.pdf', 'mime' => 'application/pdf']]], ['pageFolder' => 'c', 'isSitemap' => false, 'documentsReady' => true, 'warnings' => []], false]);
check('files[] keys now join the asset-id map', ['f1' => 600], $alResult['assetIds']);

// ImageImportService: keepInPlace forces relocate off and skips the legacy folder.
$alImgSrc = file_get_contents(__DIR__ . '/../src/services/ImageImportService.php');
check('ImageImportService: keepInPlace disables relocation and the legacy-folder fallback', true, str_contains($alImgSrc, '$relocate   = !$keepInPlace && (') && str_contains($alImgSrc, '$legacyPath = $keepInPlace ? null :'));

\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = $previousAlPlugin;

// -----------------------------------------------------------------------------
// Shared Call to Action entries (export schema 1.9.0, plugin 1.45.0).
//
// Runs the FROZEN wire contract (tests/fixtures/shared-cta-contract.json, a copy
// of ContentiQ's contract.json) through the real ImportService against a test
// double that overrides only the Craft I/O seams (lookup, save, map-row delete,
// global slot, field-layout probe). The decisions under test are the real ones.
// -----------------------------------------------------------------------------
echo "\nShared Call to Action — frozen contract\n";

use matrixcreate\contentiqimporter\helpers\SharedCta;
use matrixcreate\contentiqimporter\services\ImportService;

$sharedContract = json_decode(file_get_contents(__DIR__ . '/fixtures/shared-cta-contract.json'), true);

/** First block of the first entry of a contract case. */
function sharedCase(array $contract, int $i, int $entry = 0): array
{
    return $contract['cases'][$i]['entries'][$entry];
}

function sharedBlock(array $contract, int $i, int $entry = 0): array
{
    return sharedCase($contract, $i, $entry)['blocks'][0];
}

class SharedCtaTestService extends ImportService
{
    /** @var array<string,int> shared_id => entry id (the "CMS"). */
    public array $entries = [];
    public array $saves = [];
    public array $staleDeleted = [];
    public array $slot = [];
    public bool $slotLocked = false;
    public array $blockFields = ['ctaVariableValue', 'ctaVariableSource'];
    public bool $buttonLabelContentField = true;
    public int $nextId = 500;

    protected function _actionButtonHasLabelContentField(): bool
    {
        return $this->buttonLabelContentField;
    }

    protected function _lookupSharedCtaEntryId(string $sharedId): ?int
    {
        return $this->entries[$sharedId] ?? null;
    }

    protected function _loadSharedCtaEntryIds(): array
    {
        return array_values($this->entries);
    }

    protected function _saveSharedCtaEntry(string $sharedId, ?int $existingId, string $title, array $fieldValues, bool $viaHost, array &$result): ?int
    {
        $id = $existingId ?? ++$this->nextId;
        $this->entries[$sharedId] = $id;
        $this->saves[] = ['shared_id' => $sharedId, 'id' => $id, 'title' => $title, 'values' => $fieldValues, 'viaHost' => $viaHost];

        return $id;
    }

    protected function _ctaBlockHasField(string $handle): bool
    {
        return in_array($handle, $this->blockFields, true);
    }

    protected function _deleteStaleCtaMap(int $pageId, string $blockId): void
    {
        $this->staleDeleted[] = [$pageId, $blockId];
    }

    protected function _globalSlotLocked(): bool
    {
        return $this->slotLocked;
    }

    protected function _relateGlobalSlotToSharedEntry(int $entryId, array $variable, array &$result): string
    {
        if ($this->slotLocked) {
            $result['warnings'][] = 'Global CTA not updated — globals are locked and a global Call to Action is already chosen.';

            return 'locked';
        }

        $this->slot[] = ['entry' => $entryId, 'variable' => $variable];

        return 'saved';
    }
}

$sharedImages = new class {
    public function claimFailureReport(array $file): bool { return true; }
    public function forgetFailureReports(): void {}
    public function setAllowPrivateAssetUrls(bool $allow): void {}
    public function setMaxVideoBytes(int $bytes): void {}
    public function prepare(...$arguments): void {}
    public function moveReplacedFromProtectedFolders(bool $dryRun): array { return []; }
    public function importFromField($value, $dryRun)
    {
        return ['id' => 900, 'filename' => 'boiler.jpg', 'reused' => false, 'warning' => null];
    }
};
$sharedPlugin = new class {
    public $nodes;
    public $images;
    public $imports;
};
$sharedPlugin->nodes   = $fakePlugin->nodes;
$sharedPlugin->images  = $sharedImages;
$sharedPlugin->imports = $fakePlugin->imports;
$prevSharedPlugin      = \matrixcreate\contentiqimporter\ContentIQImporter::$plugin;
\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = $sharedPlugin;

/** A fresh double with an empty CMS and run state. */
function newSharedService(): SharedCtaTestService
{
    $svc = new SharedCtaTestService();
    (new ReflectionProperty(ImportService::class, '_config'))->setValue($svc, []);
    $svc->beginRun();

    return $svc;
}

/** Runs _resolveCtaBlocks() over one host block; returns [intent, matrixData, result]. */
function runHostBlock(SharedCtaTestService $svc, array $block, int $pageId): array
{
    $matrix      = ['new1' => ['type' => 'callToAction', 'fields' => [], '_cta' => true]];
    $consumption = ['new1' => [$block['id'] ?? 'R-1']];
    $result      = ['warnings' => []];
    $intent      = callPrivate($svc, '_resolveCtaBlocks', [&$matrix, &$consumption, [$block], &$result, false, $pageId]);

    return [$intent, $matrix, $result];
}

// --- 1. CTA page entry upsert ------------------------------------------------
$ctaEntry = sharedCase($sharedContract, 0);
$svc      = newSharedService();
$r1       = $svc->importPage($ctaEntry);

check('CTA page: imported', [true, 'calls_to_action', null], [$r1['success'], $r1['contentType'], $r1['legacyUrl']]);
check('CTA page: one entry created, keyed by shared_id', [['cta-page-101' => 501], 1], [$svc->entries, count($svc->saves)]);
check('CTA page: title follows the ContentiQ page title', 'Boiler quote', $svc->saves[0]['title']);
check('CTA page: not written via a host', false, $svc->saves[0]['viaHost']);
check('CTA page: image written, background cleared', [[900], []], [$svc->saves[0]['values']['image'], $svc->saves[0]['values']['desktopBackgroundImage']]);
check('CTA page: both buttons written', 2, count($svc->saves[0]['values']['actionButtons']));
check('CTA page: no structure/redirect data (result entryId set)', 501, $r1['entryId']);

$richText = $svc->saves[0]['values']['richText'];
check('chip: ctaVariable mark renders as span.cta-variable', true, str_contains($richText, '<span class="cta-variable">your boiler</span>'));
check('chip: coexists with the eyebrow span', true, str_contains($richText, '<span class="eyebrows">Spring offer: <span class="cta-variable">Boiler</span></span>'));

// Re-sync is idempotent: same entry, no second one.
$r2 = $svc->importPage($ctaEntry);
check('CTA page re-sync: same entry updated, count unchanged', [501, 1, 2], [$r2['entryId'], count($svc->entries), count($svc->saves)]);
check('CTA page re-sync: reports the entry as found', true, $r2['entryFound']);

// Dry run resolves the same entry and writes nothing.
$svcDry = newSharedService();
$svcDry->entries = ['cta-page-101' => 777];
$rDry = $svcDry->importPage($ctaEntry, true);
check('CTA page dry run: resolves the existing entry, writes nothing', [777, 0], [$rDry['entryId'], count($svcDry->saves)]);

// No-chip CTA page is a normal upsert.
$svc2 = newSharedService();
$r3   = $svc2->importPage(sharedCase($sharedContract, 3));
check('no-chip CTA page: upserts, no chip span', [true, false], [$r3['success'], str_contains($svc2->saves[0]['values']['richText'], 'cta-variable')]);

// --- 2. Carried host: create-if-missing ONLY ---------------------------------
$carried = sharedBlock($sharedContract, 4);
$svc     = newSharedService();
[$intent, $matrix, $res] = runHostBlock($svc, $carried, 202);
$sid = SharedCta::sharedId($carried);
check('carried host: entry created once from the carried content', [1, true, $sid], [count($svc->saves), $svc->saves[0]['viaHost'], $svc->saves[0]['shared_id']]);
check('carried host: block relates to the new entry', [$svc->entries[$sid]], $matrix['new1']['fields']['chooseCallToAction']);
check('carried host: variable value on the block', ['Boiler repair', ''], [$matrix['new1']['fields']['ctaVariableValue'], $matrix['new1']['fields']['ctaVariableSource']]);
check('carried host: placeholder marker removed, footer switch OFF', [false, false], [isset($matrix['new1']['_cta']), $intent]);

runHostBlock($svc, $carried, 203);
check('carried host: a second host in the run does not write again', 1, count($svc->saves));

$svc = newSharedService();
$svc->entries[$sid] = 321;
[, $matrix] = runHostBlock($svc, $carried, 202);
check('carried host: existing entry is NEVER updated by a host', [0, [321]], [count($svc->saves), $matrix['new1']['fields']['chooseCallToAction']]);

// --- 3. Link-only host relates; never writes ---------------------------------
$linkOnly = sharedBlock($sharedContract, 5);
$svc      = newSharedService();
$svc->entries[SharedCta::sharedId($linkOnly)] = 444;
[, $matrix] = runHostBlock($svc, $linkOnly, 212);
check('link-only host: relates to the existing entry, no save', [[444], 0], [$matrix['new1']['fields']['chooseCallToAction'], count($svc->saves)]);
check('link-only host: carriesContent is false (empty nodes/buttons/images)', false, SharedCta::carriesContent($linkOnly));
check('link-only host: stale (page, block) CTA map row deleted', [[212, 'R-1']], $svc->staleDeleted);

// --- 4. Dangling link-only (G7) ----------------------------------------------
$dangling = sharedBlock($sharedContract, 13);
$svc      = newSharedService();
[, $matrix, $res] = runHostBlock($svc, $dangling, 292);
check('dangling link-only: block omitted, nothing created, one warning', [[], 0, 1], [$matrix, count($svc->saves), count($res['warnings'])]);

// --- 5. Variable text --------------------------------------------------------
foreach ([7 => 'typed', 8 => 'host title', 9 => 'empty text= → host title', 10 => 'blank host title'] as $caseNo => $label) {
    $blk = sharedBlock($sharedContract, $caseNo);
    $svc = newSharedService();
    $svc->entries[SharedCta::sharedId($blk)] = 600;
    [, $matrix] = runHostBlock($svc, $blk, 1);
    $expected = $blk['fields']['variable_value'] ?? '';
    check("variable ({$label}): variable_value stored as sent", [$expected, ''], [$matrix['new1']['fields']['ctaVariableValue'], $matrix['new1']['fields']['ctaVariableSource']]);
}
check('blank host title: no variable_value key on the wire, nothing invented', false, array_key_exists('variable_value', sharedBlock($sharedContract, 10)['fields']));

// Site without the variable fields: block still related, one warning, no throw.
$svc = newSharedService();
$svc->blockFields = [];
$svc->entries[SharedCta::sharedId($carried)] = 5;
[, $matrix, $res] = runHostBlock($svc, $carried, 202);
check('missing variable fields: relation still written, fields skipped, warned once', [[5], false, 1], [$matrix['new1']['fields']['chooseCallToAction'], isset($matrix['new1']['fields']['ctaVariableValue']), count($res['warnings'])]);

// --- 6. Global slot (G1) -----------------------------------------------------
$global = sharedBlock($sharedContract, 11);
$svc    = newSharedService();
[$intent, $matrix] = runHostBlock($svc, $global, 272);
check('global host: slot related with variable_source page_title, no value', [true, 1, ['value' => '', 'source' => 'page_title']], [$intent, count($svc->slot), $svc->slot[0]['variable']]);
check('global host: inline block dropped, entry created once if missing', [[], 1], [$matrix, count($svc->saves)]);

$two   = $sharedContract['cases'][12]['entries'];
$svc   = newSharedService();
runHostBlock($svc, $two[0]['blocks'][0], 283);
runHostBlock($svc, $two[1]['blocks'][0], 284);
check('two global hosts: first wins — slot related once, to the first entry', [1, $svc->entries['cta-page-281']], [count($svc->slot), $svc->slot[0]['entry']]);
check('two global hosts: later host still create-if-missing for its own entry', true, isset($svc->entries['cta-page-282']));
check('two global hosts: claim survives a batch boundary (exportRunState)', ['globalCtaClaimed' => true], $svc->exportRunState());

// --- 7. Dry run resolves like a real run (same code, write gated) ------------
$svc = newSharedService();
$svc->entries[SharedCta::sharedId($linkOnly)] = 444;
$dryRes = ['warnings' => []];
$claimed = [];
check('dry run: link-only resolves to the existing entry', 444, callPrivate($svc, '_resolveCtaEntry', [$linkOnly, &$dryRes, true, 212, &$claimed]));
$svc = newSharedService();
$dryRes = ['warnings' => []];
check('dry run: missing + carried → would create, writes nothing', [null, 0], [callPrivate($svc, '_resolveCtaEntry', [$carried, &$dryRes, true, 202, &$claimed]), count($svc->saves)]);
$dryRes = ['warnings' => []];
callPrivate($svc, '_resolveCtaEntry', [$dangling, &$dryRes, true, 292, &$claimed]);
check('dry run: dangling link-only warns like a real run', 1, count($dryRes['warnings']));

// --- 7b. Dry run == real run decisions (amendment 7) --------------------------
/** Runs _resolveCtaBlocks() over a host list; returns [decisions, warnings, saves, slot count]. */
function runDecisions(array $blocks, bool $dryRun, array $existing = []): array
{
    $svc          = newSharedService();
    $svc->entries = $existing;
    $matrix       = [];
    $consumption  = [];
    foreach ($blocks as $i => $b) {
        $matrix["new{$i}"]      = ['type' => 'callToAction', 'fields' => [], '_cta' => true];
        $consumption["new{$i}"] = ['R-' . $i];
    }
    $result = ['warnings' => []];
    $before = $svc->entries;
    callPrivate($svc, '_resolveCtaBlocks', [&$matrix, &$consumption, $blocks, &$result, $dryRun, 1]);

    return [$result['sharedCtaDecisions'] ?? [], count($result['warnings']), $dryRun ? [$before === $svc->entries, count($svc->saves), count($svc->slot)] : null];
}

$dryScenarios = [
    'dangling link-only'  => [[$dangling], []],
    'carried create'      => [[$carried, $carried], []],
    'link-only relate'    => [[$linkOnly], [SharedCta::sharedId($linkOnly) => 444]],
    'two globals'         => [[$two[0]['blocks'][0], $two[1]['blocks'][0]], []],
];
foreach ($dryScenarios as $label => [$blocks, $existing]) {
    $dry  = runDecisions($blocks, true, $existing);
    $real = runDecisions($blocks, false, $existing);
    check("dry run == real run decisions: {$label}", [$real[0], $real[1]], [$dry[0], $dry[1]]);
    check("dry run writes nothing: {$label}", [true, 0, 0], $dry[2]);
}
check('dry run: decisions are non-trivial (two globals → create, slot, create, discard)', ['create', 'slot', 'create', 'discard'], array_map(fn($d) => $d['action'], runDecisions([$two[0]['blocks'][0], $two[1]['blocks'][0]], true)[0]));

// Locked globals with a chosen slot: dry == real, both slot-locked + one warning.
$lockedRun = static function (bool $dry) use ($two): array {
    $svc = newSharedService();
    $svc->slotLocked = true;
    $matrix = ['new0' => ['type' => 'callToAction', 'fields' => [], '_cta' => true]];
    $cons   = ['new0' => ['R-0']];
    $res    = ['warnings' => []];
    callPrivate($svc, '_resolveCtaBlocks', [&$matrix, &$cons, [$two[0]['blocks'][0]], &$res, $dry, 1]);

    return [array_map(fn($d) => $d['action'], $res['sharedCtaDecisions'] ?? []), count($res['warnings']), count($svc->slot)];
};
check('locked globals: real run records slot-locked + one warning, slot untouched', [['create', 'slot-locked'], 1, 0], $lockedRun(false));
check('locked globals: dry run == real run', $lockedRun(false), $lockedRun(true));

// A CTA page followed by a link-only host on a fresh CMS: dry == real.
$linkAfterPage = $linkOnly;
$linkAfterPage['fields']['shared_id'] = 'cta-page-101';
$pageThenHost = static function (bool $dry) use ($ctaEntry, $linkAfterPage): array {
    $svc = newSharedService();
    $svc->importPage($ctaEntry, $dry);
    $matrix = ['new0' => ['type' => 'callToAction', 'fields' => [], '_cta' => true]];
    $cons   = ['new0' => ['R-0']];
    $res    = ['warnings' => []];
    callPrivate($svc, '_resolveCtaBlocks', [&$matrix, &$cons, [$linkAfterPage], &$res, $dry, 1]);

    return [$res['sharedCtaDecisions'] ?? [], count($res['warnings'])];
};
check('dry run == real run: CTA page then link-only host on a fresh CMS', $pageThenHost(false), $pageThenHost(true));
check('CTA page then link-only host: host relates (not left out)', [[['shared_id' => 'cta-page-101', 'action' => 'relate']], 0], $pageThenHost(true));

// A non-shared global CTA taking the slot clears the variable fields.
$gsLayout = new class {
    public function getFieldByHandle($h) { return in_array($h, ['globalCtaVariableValue', 'globalCtaVariableSource'], true) ? new stdClass() : null; }
};
$gs = new class($gsLayout) {
    public array $set = [];
    public function __construct(public $layout) {}
    public function getFieldLayout() { return $this->layout; }
    public function setFieldValue($h, $v) { $this->set[$h] = $v; }
};
callPrivate(newSharedService(), '_clearGlobalCtaVariable', [$gs, []]);
check('non-shared global takes the slot: variable value and source cleared', ['globalCtaVariableValue' => '', 'globalCtaVariableSource' => ''], $gs->set);
check('ImportPagesJob locked branch also keeps CTA slug out of the map', true, str_contains(file_get_contents(__DIR__ . '/../src/jobs/ImportPagesJob.php'), "if (\$pageSlug !== '' && !\$this->_isUrlLessType(\$contentType))"));
check('import --file keeps CTA pages out of slug map and hierarchy', 3, substr_count(file_get_contents(__DIR__ . '/../src/console/controllers/ImportController.php'), '$isCtaPage'));

// importPage() dry run reaches the host resolver too (page with a dangling host).
$importSrcDry = file_get_contents(__DIR__ . '/../src/services/ImportService.php');
check('importPage dry run calls _resolveCtaBlocks with $dryRun = true before returning', true, str_contains($importSrcDry, '$this->_resolveCtaBlocks($dryMatrix, $dryConsumption, $ctaBlocks, $result, true, $pageId);'));
check('ImportPagesJob never maps a Call to Action slug to an entry id', true, str_contains(file_get_contents(__DIR__ . '/../src/jobs/ImportPagesJob.php'), "\$slug !== '' && !\$this->_isUrlLessType(\$contentType)") && str_contains(file_get_contents(__DIR__ . '/../src/jobs/ImportPagesJob.php'), '$contentType === SharedCta::CONTENT_TYPE || $contentType === Testimonials::CONTENT_TYPE'));

// --- 8. Per-page CTAs never adopt a shared entry -----------------------------
$svc = newSharedService();
$svc->entries['cta-page-101'] = 501;
check('shared entry ids are the protected set per-page CTAs must exclude', [501], callPrivate($svc, '_sharedCtaEntryIds'));
$importSrc = file_get_contents(__DIR__ . '/../src/services/ImportService.php');
check('_resolveCtaEntry excludes protected ids from mapped lookup AND title fallback', true,
    substr_count($importSrc, "in_array((int)\$mappedElementId, \$protectedIds, true)") === 2
    && substr_count($importSrc, "\$titleQuery->id(array_merge(['not'], \$protectedIds))") === 2);
check('legacy global CTA never overwrites a shared entry in the slot', true, str_contains($importSrc, 'in_array((int)$entry->id, $this->_sharedCtaEntryIds(), true)'));

// --- 9. Unchanged paths ------------------------------------------------------
check('unlinked CTA block: no shared_id, source untouched', [null, 'page'], [SharedCta::sharedId(sharedBlock($sharedContract, 15)), callPrivate($svc, '_ctaSource', [sharedBlock($sharedContract, 15)])]);
check('broken link falls back to a per-page block (no shared_id)', null, SharedCta::sharedId(sharedBlock($sharedContract, 14)));
$noCapHost = sharedBlock($sharedContract, 16, 1);
check('no-capability pull: the host carries the CTA content (old importer path)', [true, true], [SharedCta::carriesContent($noCapHost), SharedCta::sharedId($noCapHost) !== null]);
check('no-capability pull: no calls_to_action entry in the envelope', [], array_values(array_filter(
    $sharedContract['cases'][16]['entries'],
    fn($e) => ($e['document']['content_type'] ?? null) === 'calls_to_action',
)));
check('unknown mark still renders as plain text (old behaviour)', '<p>hello</p>', $sharedPlugin->nodes->render([
    ['type' => 'paragraph', 'text' => 'hello', 'content' => [['type' => 'text', 'text' => 'hello', 'marks' => [['type' => 'bananas']]]]],
]));

// --- 10. Planner: CTA pages first --------------------------------------------
$ctaPlan = (new \matrixcreate\contentiqimporter\services\SyncPlanner())->plan(['pages' => [
    ['document' => ['id' => 1, 'slug' => 'home', 'is_homepage' => false, 'content_type' => null]],
    ['document' => ['id' => 2, 'slug' => 'about', 'is_homepage' => false, 'content_type' => null]],
    ['document' => ['id' => 101, 'slug' => 'about', 'is_homepage' => false, 'content_type' => 'calls_to_action']],
]]);
check('planner: Call to Action pages get the lowest run positions', [[101, 0], [1, 1], [2, 2]], array_map(fn($p) => [$p['contentiq_page_id'], $p['position']], $ctaPlan['pages']));
check('planner: a CTA slug never flags a page slug as duplicate', [false, false, false], array_column($ctaPlan['pages'], 'duplicate_slug'));

// --- 11. Capability header ---------------------------------------------------
$apiSrc = file_get_contents(__DIR__ . '/../src/services/ContentIQApiService.php');
$cpSrc  = file_get_contents(__DIR__ . '/../src/controllers/CpController.php');
check('capability header sent on every pull GET (service + widget fetch) from ONE method', [true, true, true], [
    str_contains($apiSrc, "'X-ContentiQ-Capabilities' => self::capabilities()"),
    str_contains($cpSrc, "'X-ContentiQ-Capabilities' => ContentIQApiService::capabilities()"),
    substr_count($apiSrc . $cpSrc, "'shared-cta'") === 1, // the one definition
]);

require_once __DIR__ . '/../src/services/ContentIQApiService.php';

// cta-button-variable is announced only when the actionButton entry type has labelContent.
foreach ([true, false] as $hasLabelContent) {
    $capBuilder = new \matrixcreate\contentiqimporter\services\MatrixBuilder();
    $capBuilder->entryTypeFieldProbe = static fn(string $type, string $handle): bool => $hasLabelContent && $type === 'actionButton' && $handle === 'labelContent';
    $capPlugin = new class { public $matrixBuilder; };
    $capPlugin->matrixBuilder = $capBuilder;
    \matrixcreate\contentiqimporter\ContentIQImporter::$plugin = $capPlugin;
    check(
        $hasLabelContent ? 'capabilities: labelContent field present announces cta-button-variable' : 'capabilities: no labelContent field, no cta-button-variable',
        $hasLabelContent ? 'shared-cta, testimonials, cta-button-variable' : 'shared-cta, testimonials',
        \matrixcreate\contentiqimporter\services\ContentIQApiService::capabilities(),
    );
}
\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = $sharedPlugin;

// --- 12. Button label chip (buttons[].label_content, schema 1.11.0) ----------
$expectRuns = $sharedContract['cases'][1]['entries'][0]['blocks'][0]['fields']['buttons'][0]['label_content'];
$expectJson = json_encode($expectRuns, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

$svc = newSharedService();
$svc->importPage(sharedCase($sharedContract, 1));
$btn = $svc->saves[0]['values']['actionButtons']['new1']['fields'];
check('button chip (CTA page): labelContent is the runs as JSON, joined text is the label', [$expectJson, 'Visit Oakfield today'], [$btn['labelContent'], implode('', array_column(json_decode($btn['labelContent'], true), 'text'))]);

$svc = newSharedService();
$svc->importPage(sharedCase($sharedContract, 0));
check('button without a chip: labelContent written as empty string', ['', ''], array_map(fn($b) => $b['fields']['labelContent'], array_values($svc->saves[0]['values']['actionButtons'])));

$svc = newSharedService();
$hostBlk = sharedBlock($sharedContract, 2);
[, $matrix] = runHostBlock($svc, $hostBlk, 232);
check('button chip (carried host): entry written with labelContent', [$expectJson], array_map(fn($b) => $b['fields']['labelContent'], array_values($svc->saves[0]['values']['actionButtons'])));

// The ctaButton-node path (blocks whose buttons arrive as nodes) carries it too.
$nodeBlk = sharedBlock($sharedContract, 1);
$nodeBlk['fields']['nodes'][] = ['type' => 'ctaButton', 'label' => 'Visit Oakfield today', 'url' => 'https://example.com/visit', 'label_content' => $expectRuns];
unset($nodeBlk['fields']['buttons']);
$svc = newSharedService();
$res = ['warnings' => [], 'images' => []];
$vals = callPrivate($svc, '_buildCtaContentValues', [$nodeBlk, false, &$res]);
check('button chip (ctaButton node path): labelContent written', $expectJson, $vals['actionButtons']['new1']['fields']['labelContent']);

// Site without the field: nothing written, ONE warning per run, label untouched.
$svc = newSharedService();
$svc->buttonLabelContentField = false;
$svc->importPage(sharedCase($sharedContract, 1));
$r = $svc->importPage(sharedCase($sharedContract, 1));
$noField = $svc->saves[0]['values']['actionButtons']['new1']['fields'];
check('button chip, field missing: no labelContent key, import still succeeds', [false, true], [array_key_exists('labelContent', $noField), $r['success']]);
$svc = newSharedService();
$svc->buttonLabelContentField = false;
$a = $svc->importPage(sharedCase($sharedContract, 1));
$b = $svc->importPage(sharedCase($sharedContract, 1));
check('button chip, field missing: one warning per run, not per page', 1, count(array_filter(array_merge($a['warnings'] ?? [], $b['warnings'] ?? []), fn($w) => str_contains($w, 'labelContent'))));

\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = $prevSharedPlugin;

// -----------------------------------------------------------------------------
// Testimonials page entries (export schema 1.10.0, plugin 1.46.0).
//
// Runs the FROZEN wire contract (tests/fixtures/testimonials-contract.json, a
// byte-identical copy of ContentiQ's contract.json) through the real
// ImportService / SyncPlanner / MatrixBuilder against a test double that
// overrides only the two Craft I/O seams (entry lookup, entry save).
// -----------------------------------------------------------------------------
echo "\nTestimonials — frozen contract\n";

use matrixcreate\contentiqimporter\helpers\Testimonials;

$testiFixturePath = __DIR__ . '/fixtures/testimonials-contract.json';
$testiContract    = json_decode(file_get_contents($testiFixturePath), true);

check('contract copy is byte-identical to ContentiQ tests/Fixtures/testimonials/contract.json (checksum)',
    '26474c2e42fff15a2a6b27740e334399adcf8891007642588ae2d7d44da374e6', hash_file('sha256', $testiFixturePath));
check('contract: schema_version 1.10.0 and the generated _note', [true, '1.10.0'], [
    str_starts_with($testiContract['_note'], 'GENERATED by tests/Feature/Testimonials/TestimonialsContractTest.php'),
    $testiContract['schema_version'],
]);
check('shared-cta contract copy carries schema_version 1.11.0', '1.11.0', json_decode(file_get_contents(__DIR__ . '/fixtures/shared-cta-contract.json'), true)['schema_version']);
check('contract: the nine frozen cases are all present', 9, count($testiContract['cases']));

class TestimonialsTestService extends ImportService
{
    /** @var array{id: int, section: string}|null The "CMS" entry the page maps to. */
    public ?array $existing = null;
    public array $saves = [];
    public int $nextId = 700;

    protected function _lookupTestimonialEntry(array $data): ?array
    {
        return $this->existing;
    }

    protected function _saveTestimonialEntry(?int $existingId, array $data, bool $postDate, string $title, string $slug, array $fieldValues, array &$result): ?int
    {
        $id = $existingId ?? ++$this->nextId;
        $this->saves[] = ['existingId' => $existingId, 'title' => $title, 'slug' => $slug, 'values' => $fieldValues];

        return $id;
    }
}

$testiPlugin = new class {
    public $nodes;
    public $images;
    public $imports;
};
$testiPlugin->nodes   = $fakePlugin->nodes;
$testiPlugin->images  = $fakePlugin->images;
$testiPlugin->imports = $fakePlugin->imports;
$prevTestiPlugin      = \matrixcreate\contentiqimporter\ContentIQImporter::$plugin;
\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = $testiPlugin;

function newTestimonialsService(?array $existing = null, array $config = []): TestimonialsTestService
{
    $svc = new TestimonialsTestService();
    (new ReflectionProperty(ImportService::class, '_config'))->setValue($svc, $config);
    $svc->beginRun();
    $svc->existing = $existing;

    return $svc;
}

function testimonialEntry(array $contract, int $case, int $entry = 0): array
{
    return $contract['cases'][$case]['entries'][$entry];
}

// --- 1. New entry from the rating case ---------------------------------------
$rated = testimonialEntry($testiContract, 0);
$svc   = newTestimonialsService();
$r     = $svc->importPage($rated);

check('rated testimonial: imported, content type, no legacy url', [true, 'testimonials', null, 'Testimonials'], [$r['success'], $r['contentType'], $r['legacyUrl'], $r['sectionLabel']]);
check('rated testimonial: ONE entry created, keyed title + slug from the document', [1, null, 'Mary Potter', 'mary-potter-401'], [count($svc->saves), $svc->saves[0]['existingId'], $svc->saves[0]['title'], $svc->saves[0]['slug']]);
check('rated testimonial: quote HTML, customer name, rating as the string 5', [
    'quote'        => '<p>Brilliant service.<br>Would use again.</p>',
    'customerName' => 'Mary Potter',
    'starRating'   => '5',
], $svc->saves[0]['values']);
check('rated testimonial: result carries the new entry id', 701, $r['entryId']);

// --- 2. No rating, no customer name ------------------------------------------
$bare = testimonialEntry($testiContract, 1);
check('bare testimonial: the wire has no rating key at all', false, array_key_exists('rating', $bare['fields']));
$svc = newTestimonialsService();
$svc->importPage($bare);
check('bare CREATE: customerName empty, rating blanked explicitly', ['quote' => '<p>Lovely.</p>', 'customerName' => '', 'starRating' => ''], $svc->saves[0]['values']);

$svc = newTestimonialsService(['id' => 55, 'section' => 'testimonials']);
$r   = $svc->importPage($bare);
check('bare UPDATE: stored rating is left alone (no starRating key at all)', ['quote' => '<p>Lovely.</p>', 'customerName' => ''], $svc->saves[0]['values']);
check('bare UPDATE: the existing entry is updated in place', [55, true, 55], [$svc->saves[0]['existingId'], $r['entryFound'], $r['entryId']]);

$svc = newTestimonialsService(['id' => 55, 'section' => 'testimonials']);
$svc->importPage($rated);
check('rated UPDATE: the wire rating is written', '5', $svc->saves[0]['values']['starRating']);

// --- 3. Converted page: fields only, never a body ----------------------------
$converted = testimonialEntry($testiContract, 2);
check('converted page: wire has neither blocks nor content', [false, false], [array_key_exists('blocks', $converted), array_key_exists('content', $converted)]);
$svc = newTestimonialsService();
$r   = $svc->importPage($converted);
check('converted page: imported from fields only', [true, 1, '<p>Brilliant service.<br>Would use again.</p>'], [$r['success'], count($svc->saves), $svc->saves[0]['values']['quote']]);

// --- 4. Quote conversion (CKEditor) ------------------------------------------
check('quote: < & > escaped, blank line = paragraph, newline = <br>',
    '<p>5 &lt; 6 &amp; 7 &gt; 3</p><p>Second<br>line</p>',
    Testimonials::quoteHtml("5 < 6 & 7 > 3\n\nSecond\nline"));
check('quote: CRLF, extra blank lines and edge whitespace', '<p>A</p><p>B<br>C</p>', Testimonials::quoteHtml("  A\r\n\r\n\r\n\nB\r\nC \n"));
check('quote: an HTML-looking quote is shown as text, never markup', '<p>&lt;script&gt;alert(1)&lt;/script&gt;</p>', Testimonials::quoteHtml('<script>alert(1)</script>'));
check('quote: quotes and apostrophes are left as typed', '<p>"It\'s great"</p>', Testimonials::quoteHtml('"It\'s great"'));
check('quote: blank / non-string is empty', ['', '', ''], [Testimonials::quoteHtml("  \n "), Testimonials::quoteHtml(null), Testimonials::quoteHtml(5)]);
$escaped = $rated;
$escaped['fields']['quote'] = "Cost < 5 & fast\n\nWould use again";
$svc = newTestimonialsService();
$svc->importPage($escaped);
check('quote through importPage(): escaped and paragraphed', '<p>Cost &lt; 5 &amp; fast</p><p>Would use again</p>', $svc->saves[0]['values']['quote']);

// --- 5. Rating strings -------------------------------------------------------
check('rating: 1..5 become the strings the Dropdown stores', ['1', '2', '3', '4', '5'], array_map(fn($n) => Testimonials::rating(['rating' => $n]), [1, 2, 3, 4, 5]));
check('rating: absent / out of range / junk count as none', [null, null, null, null, null], [
    Testimonials::rating([]), Testimonials::rating(['rating' => 0]), Testimonials::rating(['rating' => 6]),
    Testimonials::rating(['rating' => 3.5]), Testimonials::rating(['rating' => null]),
]);

// --- 6. Fixed route beats a Mappings row; no generic path --------------------
$svc = newTestimonialsService(null, ['content_types' => ['testimonials' => ['section' => 'articles', 'entryType' => 'article', 'contentField' => 'articleContent']]]);
$r   = $svc->importPage($rated);
check('a testimonials Mappings row is ignored: the testimonial path ran', [true, 1, 'Testimonials'], [$r['success'], count($svc->saves), $r['sectionLabel']]);

// --- 7. Adoption: wrong section is skipped untouched -------------------------
$svc = newTestimonialsService(['id' => 91, 'section' => 'articles']);
$r   = $svc->importPage($rated);
check('adopted entry in another section: skipped, no write', [true, true, 0, null, true], [$r['success'], $r['skipped'], count($svc->saves), $r['entryId'], $r['entryFound']]);
check('adopted entry in another section: one warning naming the section', [1, true], [count($r['warnings']), str_contains($r['warnings'][0], "'articles' section")]);

// --- 8. Dry run + incomplete payload -----------------------------------------
$svc = newTestimonialsService(['id' => 55, 'section' => 'testimonials']);
$r   = $svc->importPage($rated, true);
check('dry run: resolves the existing entry, writes nothing', [true, 0, 55], [$r['success'], count($svc->saves), $r['entryId']]);

$blank = $rated;
$blank['fields']['quote'] = "  \n ";
$svc = newTestimonialsService();
$r   = $svc->importPage($blank);
check('blank quote (never sent by ContentiQ): skipped with a warning, nothing created', [true, true, 0, 1], [$r['success'], $r['skipped'], count($svc->saves), count($r['warnings'])]);

// --- 9. Planner: batch with skipped_pages ------------------------------------
$batchCase = $testiContract['cases'][3];
$tPlan     = (new \matrixcreate\contentiqimporter\services\SyncPlanner())->plan(['pages' => $batchCase['entries'], 'skipped_pages' => $batchCase['skipped_pages']]);
check('planner: both entries planned, skipped_pages never become pages', [2, [431, 432]], [count($tPlan['pages']), array_column($tPlan['pages'], 'contentiq_page_id')]);
check('planner: a testimonial slug never flags a page slug as duplicate', [false, false], array_column($tPlan['pages'], 'duplicate_slug'));
check('planner: three skipped_pages reported as warnings, carried in run state', [3, 3], [count($tPlan['warnings']), count($tPlan['state']['skippedTestimonials'])]);
check('planner: skipped warning names the page and the fix', "Testimonial 'No Quote Yet' (page 433) was not imported — it needs a Quote and a title in ContentiQ.", $tPlan['warnings'][0]);
check('planner: a blank skipped title reads as untitled', "Testimonial untitled (page 435) was not imported — it needs a Quote and a title in ContentiQ.", $tPlan['warnings'][2]);
$noSkipPlan = (new \matrixcreate\contentiqimporter\services\SyncPlanner())->plan(['pages' => $batchCase['entries']]);
check('planner: no skipped_pages key (old ContentiQ / no capability) is tolerated, state unchanged', [[], ['homepageSlug', 'pulledAt']], [$noSkipPlan['warnings'], array_keys($noSkipPlan['state'])]);
$emptySkipPlan = (new \matrixcreate\contentiqimporter\services\SyncPlanner())->plan(['pages' => $batchCase['entries'], 'skipped_pages' => []]);
check('planner: skipped_pages [] adds nothing', [], $emptySkipPlan['warnings']);
check('planner: a malformed skipped_pages is tolerated', [], (new \matrixcreate\contentiqimporter\services\SyncPlanner())->plan(['pages' => [], 'skipped_pages' => 'oops'])['warnings']);

// --- 10. Host listing -> Testimonials block ----------------------------------
$listingBlock = $testiContract['cases'][5]['entries'][0]['blocks'][0];
$listingNodes = [
    ['type' => 'heading', 'level' => 2, 'text' => 'What our customers say'],
    ['type' => 'paragraph', 'text' => '[Testimonials Listing]', 'content' => [['type' => 'text', 'text' => '[Testimonials Listing]']]],
];
$withNodes = $listingBlock;
$withNodes['fields']['nodes'] = $listingNodes;
$withNodes['fields']['limit']  = 3;

$buildListing = static function(array $block, bool $hasTestimonialsType) use ($testiPlugin): array {
    $b = new \matrixcreate\contentiqimporter\services\MatrixBuilder();
    $b->prepare(['blockOverrides' => []]);
    $b->entryTypeFieldProbe = static fn(string $type, string $handle): bool => $hasTestimonialsType && $type === 'testimonials' && $handle === 'richText';

    return $b->build([$block]);
};

$built = $buildListing($withNodes, true);
check('listing of testimonials: outer block is `testimonials` (not collectionListing)', 'testimonials', $built['matrixData']['new1']['type'] ?? null);
check('listing: intro text kept, [Testimonials Listing] placeholder dropped from richText; limit ignored', ['richText' => '<h2>What our customers say</h2>', 'contentiqNotes' => '[Testimonials Listing]'], $built['matrixData']['new1']['fields'] ?? null);
check('listing: no "unknown collection" warning', [], $built['warnings']);
check('listing: the never-opened-Export-tab case (empty nodes) still maps, richText empty', ['testimonials', ['richText' => '', 'contentiqNotes' => '[Testimonials Listing]']], (function() use ($buildListing, $listingBlock) {
    $b = $buildListing($listingBlock, true);
    return [$b['matrixData']['new1']['type'] ?? null, $b['matrixData']['new1']['fields'] ?? null];
})());
$noCapListing = $testiContract['cases'][6]['entries'][0]['blocks'][0];
check('listing from an importer pull WITHOUT the capability is the same block', $listingBlock['fields']['collection'], $noCapListing['fields']['collection']);
check('another collection stays a Collection Listing', 'collectionListing', $buildListing(['type' => 'collection_listing', 'fields' => ['collection' => 'blog', 'nodes' => []]], true)['matrixData']['new1']['type'] ?? null);
check('a site with no Testimonials block type keeps the generic listing (and its warning)', ['collectionListing', 1], (function() use ($buildListing, $listingBlock) {
    $b = $buildListing($listingBlock, false);
    return [$b['matrixData']['new1']['type'] ?? null, count($b['warnings'])];
})());

// --- 11. Every touchpoint has its twin (source checks) -----------------------
$impSrc  = file_get_contents(__DIR__ . '/../src/services/ImportService.php');
$jobSrc  = file_get_contents(__DIR__ . '/../src/jobs/ImportPagesJob.php');
$planSrc = file_get_contents(__DIR__ . '/../src/services/SyncPlanner.php');
$conSrc  = file_get_contents(__DIR__ . '/../src/console/controllers/ImportController.php');
$finSrc  = file_get_contents(__DIR__ . '/../src/jobs/FinaliseRunJob.php');
check('importPage dispatches testimonials ahead of the generic collection child path', true,
    strpos($impSrc, 'Testimonials::CONTENT_TYPE) {' . "\n" . '                return $this->_importTestimonialPage') < strpos($impSrc, 'return $this->_importCollectionChild($data, $contentType'));
check('findExistingEntry pins the slug fallback to the testimonials section before the Mappings route', true,
    strpos($impSrc, '->section(Testimonials::SECTION_HANDLE)') < strpos($impSrc, '$route = $this->getContentTypeRoute($contentType);'));
check('ImportPagesJob: section label + slug-map exclusion (both places)', [true, 2], [
    str_contains($jobSrc, '$lookupSection = Testimonials::SECTION_HANDLE;'),
    substr_count($jobSrc, '!$this->_isUrlLessType($contentType)'),
]);
check('SyncPlanner + console import: testimonial slugs stay out of the page slug sets', [true, true], [
    str_contains($planSrc, 'Testimonials::CONTENT_TYPE'),
    str_contains($conSrc, 'Testimonials::CONTENT_TYPE'),
]);
check('CpController: Testimonials in the Sync screen sections and group routing', true, substr_count($cpSrc, 'Testimonials::SECTION_HANDLE') >= 3 && str_contains($cpSrc, 'Testimonials::CONTENT_TYPE'));
check('report step shows the skipped testimonials once', true, str_contains($finSrc, "['skippedTestimonials']"));


// --- 12. Quote: whitespace-only lines are blank lines ------------------------
check('quote: a whitespace-only line separates paragraphs', '<p>A</p><p>B</p>', Testimonials::quoteHtml("A\n   \t\nB"));
check('quote: a line of only spaces between does not leave a stray <br>', '<p>A</p><p>B<br>C</p>', Testimonials::quoteHtml("A\n \nB\nC"));

// --- 13. `testimonials_listing` is not a wire block type ----------------------
$wireBuilder = new \matrixcreate\contentiqimporter\services\MatrixBuilder();
$wireBuilder->prepare(['blockOverrides' => []]);
$wireBuilder->entryTypeFieldProbe = static fn(string $type, string $handle): bool => true;
$wireBuilt = $wireBuilder->build([['type' => 'testimonials_listing', 'fields' => ['nodes' => []]]]);
check('a wire block of type testimonials_listing is unknown: skipped, nothing emitted', [[], true], [$wireBuilt['matrixData'], $wireBuilt['blockReport'][0]['skipped'] ?? null]);
check('the real testimonials listing still maps after the guard', 'testimonials', $wireBuilder->build([$withNodes])['matrixData']['new1']['type'] ?? null);

// --- 14. Real lookup + lock logic (in-memory Query / Entry stubs) ------------
require_once __DIR__ . '/fixtures/craft-db-stubs.php';

use craft\db\Query as StubQuery;
use craft\elements\Entry as StubEntry;

class LookupTestimonialsService extends ImportService
{
    public array $saves = [];

    public function getContentTypeRoute(?string $contentType): ?array
    {
        return null;
    }

    public function importPageAssetsOnly(array $data, bool $dryRun = false, ?\craft\elements\Entry $entry = null): array
    {
        return ['pageAssets' => [], 'pageFiles' => [], 'folders' => ['created' => 0], 'warnings' => [], 'assetIds' => []];
    }

    protected function _saveTestimonialEntry(?int $existingId, array $data, bool $postDate, string $title, string $slug, array $fieldValues, array &$result): ?int
    {
        $this->saves[] = ['existingId' => $existingId, 'values' => $fieldValues];

        return $existingId ?? 900;
    }
}

function resetLookupWorld(): LookupTestimonialsService
{
    StubQuery::$tables = ['{{%contentiq_entry_syncs}}' => []];
    StubEntry::$store  = [];
    $svc = new LookupTestimonialsService();
    (new ReflectionProperty(ImportService::class, '_config'))->setValue($svc, []);
    $svc->beginRun();

    return $svc;
}

$tPage = fn(int $id, string $slug) => ['document' => ['id' => $id, 'slug' => $slug, 'title' => 'T', 'content_type' => 'testimonials'], 'fields' => ['quote' => 'Q', 'customer_name' => 'N']];

// Step 0: the page id maps straight to the entry, whatever section it is in (adoption).
$svc = resetLookupWorld();
StubEntry::make(10, 'articles', 'some-old-slug');
StubQuery::$tables['{{%contentiq_entry_syncs}}'][] = ['element_id' => 10, 'contentiq_page_id' => 401, 'locked' => 0];
check('step 0: a mapped page id resolves to the entry even in another section and with a different slug', 10, $svc->findExistingEntry($tPage(401, 'mary-potter-401'))?->id);

// Slug fallback is pinned to the testimonials section.
$svc = resetLookupWorld();
StubEntry::make(11, 'articles', 'mary-potter-401');
check('slug fallback ignores the same slug in another section', null, $svc->findExistingEntry($tPage(401, 'mary-potter-401')));
StubEntry::make(12, 'testimonials', 'mary-potter-401');
check('slug fallback finds it in the testimonials section', 12, $svc->findExistingEntry($tPage(401, 'mary-potter-401'))?->id);

// A stale mapping (element gone) falls through to the slug.
$svc = resetLookupWorld();
StubQuery::$tables['{{%contentiq_entry_syncs}}'][] = ['element_id' => 99, 'contentiq_page_id' => 401, 'locked' => 1];
StubEntry::make(12, 'testimonials', 'mary-potter-401');
check('a mapping to a trashed/missing element falls through to the slug lookup', 12, $svc->findExistingEntry($tPage(401, 'mary-potter-401'))?->id);

// _lookupTestimonialEntry (the real seam) reports id + section.
$svc = resetLookupWorld();
StubEntry::make(10, 'articles', 'x');
StubQuery::$tables['{{%contentiq_entry_syncs}}'][] = ['element_id' => 10, 'contentiq_page_id' => 401, 'locked' => 0];
check('_lookupTestimonialEntry returns id and section handle', ['id' => 10, 'section' => 'articles'], callPrivate($svc, '_lookupTestimonialEntry', [$tPage(401, 'a')]));

// --- ImportPagesJob::_processPage() lock check, real logic -------------------
\Craft::$app = new class {
    public $entries;

    public function __construct()
    {
        $this->entries = new class {
            public function getSectionByHandle(string $handle): ?object
            {
                return (object)['name' => ucfirst($handle)];
            }
        };
    }
};

require_once __DIR__ . '/../src/services/SyncRunService.php';
require_once __DIR__ . '/../src/jobs/ImportPagesJob.php';

$runJob = static function (LookupTestimonialsService $svc, array $payload) {
    $marks = [];
    $syncRuns = new class($marks) {
        public function __construct(public array &$marks)
        {
        }

        public function markPage(int $rowId, string $status, ?int $entryId, array $result): void
        {
            $this->marks[] = ['status' => $status, 'entryId' => $entryId, 'result' => $result];
        }
    };
    $jobPlugin = new class {
        public $syncRuns;
        public $imports;
        public $nodes;
        public $images;
    };
    $jobPlugin->images   = new class {
        public function forgetFailureReports(): void {}
    };
    $jobPlugin->nodes    = new \matrixcreate\contentiqimporter\services\NodesRenderer();
    $jobPlugin->syncRuns = $syncRuns;
    $jobPlugin->imports  = $svc;
    $prev = \matrixcreate\contentiqimporter\ContentIQImporter::$plugin;
    \matrixcreate\contentiqimporter\ContentIQImporter::$plugin = $jobPlugin;

    $job = (new ReflectionClass(\matrixcreate\contentiqimporter\jobs\ImportPagesJob::class))->newInstanceWithoutConstructor();
    (new ReflectionProperty($job, '_sectionHandle'))->setValue($job, 'pages');
    callPrivate($job, '_processPage', [[
        'id' => 1, 'payload' => $payload, 'duplicate_slug' => false,
        'contentiq_page_id' => $payload['document']['id'],
    ]]);
    $map = (new ReflectionProperty($job, '_slugToEntryId'))->getValue($job);

    \matrixcreate\contentiqimporter\ContentIQImporter::$plugin = $prev;

    return [$marks, $map];
};

// Locked adopted entry in the wrong section: skipped-locked, nothing written.
$svc = resetLookupWorld();
StubEntry::make(10, 'articles', 'old');
StubQuery::$tables['{{%contentiq_entry_syncs}}'][] = ['element_id' => 10, 'contentiq_page_id' => 401, 'locked' => 1, 'notes' => ''];
[$marks, $slugMap] = $runJob($svc, $tPage(401, 'mary-potter-401'));
check('job: a locked adopted entry is skipped-locked and never written', [\matrixcreate\contentiqimporter\services\SyncRunService::STATUS_SKIPPED_LOCKED, 0, true], [$marks[0]['status'], count($svc->saves), $marks[0]['result']['skippedLocked']]);
check('job: a Testimonials slug never enters the card/parent slug map', [], $slugMap);

// No sync row at all = locked (the safe default).
$svc = resetLookupWorld();
StubEntry::make(12, 'testimonials', 'mary-potter-401');
[$marks] = $runJob($svc, $tPage(401, 'mary-potter-401'));
check('job: an entry with no sync row is treated as locked', [\matrixcreate\contentiqimporter\services\SyncRunService::STATUS_SKIPPED_LOCKED, 0], [$marks[0]['status'], count($svc->saves)]);

// Unlocked, in the testimonials section: updated in place.
$svc = resetLookupWorld();
StubEntry::make(12, 'testimonials', 'mary-potter-401');
StubQuery::$tables['{{%contentiq_entry_syncs}}'][] = ['element_id' => 12, 'contentiq_page_id' => 401, 'locked' => 0, 'notes' => ''];
[$marks, $slugMap] = $runJob($svc, $tPage(401, 'mary-potter-401'));
check('job: unlocked adopted entry in the testimonials section is updated in place', [\matrixcreate\contentiqimporter\services\SyncRunService::STATUS_IMPORTED, 12, 12, []], [$marks[0]['status'], $marks[0]['entryId'], $svc->saves[0]['existingId'], $slugMap]);

// Unlocked but in the wrong section: imported row is a skip with no entry id (never acked or locked).
$svc = resetLookupWorld();
StubEntry::make(10, 'articles', 'old');
StubQuery::$tables['{{%contentiq_entry_syncs}}'][] = ['element_id' => 10, 'contentiq_page_id' => 401, 'locked' => 0, 'notes' => ''];
[$marks] = $runJob($svc, $tPage(401, 'mary-potter-401'));
check('job: unlocked entry in another section is skipped by the import — no write, no entry id, flagged skipped', [0, null, true], [count($svc->saves), $marks[0]['entryId'], $marks[0]['result']['skipped'] ?? false]);

// Brand-new page: created, still no slug-map entry.
$svc = resetLookupWorld();
[$marks, $slugMap] = $runJob($svc, $tPage(777, 'brand-new'));
check('job: a new testimonial is created and its slug stays out of the map', [1, null, []], [count($svc->saves), $svc->saves[0]['existingId'], $slugMap]);

// --- 15. Widget sync guard ----------------------------------------------------
use matrixcreate\contentiqimporter\helpers\WidgetSyncGuard;

require_once __DIR__ . '/../src/helpers/WidgetSyncGuard.php';
check('widget: a written result passes through (no skip response)', null, WidgetSyncGuard::skippedResponse(['success' => true, 'entryId' => 5, 'warnings' => []]));
$wSkip = WidgetSyncGuard::skippedResponse(['success' => true, 'skipped' => true, 'entryId' => null, 'warnings' => ['In the wrong section.']]);
check('widget: a skipped result returns the warnings as a failure the widget can show', [false, 'In the wrong section.', ['In the wrong section.'], true], [$wSkip['success'], $wSkip['error'], $wSkip['warnings'], $wSkip['skipped']]);
check('widget: a skip with no warning still says nothing was imported', 'Nothing was imported for this entry.', WidgetSyncGuard::skippedResponse(['skipped' => true])['error']);

$widgetSrc = file_get_contents(__DIR__ . '/../src/controllers/CpController.php');
$wStart    = strpos($widgetSrc, 'public function actionWidgetSync');
$wGuard    = strpos($widgetSrc, 'WidgetSyncGuard::skippedResponse($result)', $wStart);
check('widget: the skip guard runs after importPage() and BEFORE the sync-row upsert, lock and ack', true,
    $wGuard > strpos($widgetSrc, 'imports->importPage($data, dryRun: false)', $wStart)
    && $wGuard < strpos($widgetSrc, "->insert('{{%contentiq_entry_syncs}}'", $wStart)
    && $wGuard < strpos($widgetSrc, '->ackPages([$pageId])', $wStart)
    && $wGuard < strpos($widgetSrc, 'runPostPasses(', $wStart));

\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = $prevTestiPlugin;

// -----------------------------------------------------------------------------
// Moved and Unsorted files (export schema 1.12.0, plugin 1.48.0).
// -----------------------------------------------------------------------------
require_once __DIR__ . '/fixtures/craft-asset-stubs.php';
require_once __DIR__ . '/../src/helpers/AssetRekey.php';
require_once __DIR__ . '/../src/helpers/UnsortedFiles.php';
require_once __DIR__ . '/../src/helpers/UrlSafety.php';
require_once __DIR__ . '/../src/helpers/SyncQueueConfig.php';
require_once __DIR__ . '/../src/models/SyncRun.php';
require_once __DIR__ . '/../src/services/AssetRekeyService.php';
require_once __DIR__ . '/../src/jobs/UnsortedFilesJob.php';
require_once __DIR__ . '/../src/jobs/FinaliseRunJob.php';

use matrixcreate\contentiqimporter\helpers\AssetRekey;
use matrixcreate\contentiqimporter\helpers\UnsortedFiles;
use matrixcreate\contentiqimporter\jobs\FinaliseRunJob;
use matrixcreate\contentiqimporter\jobs\UnsortedFilesJob;
use matrixcreate\contentiqimporter\models\SyncRun;
use matrixcreate\contentiqimporter\services\AssetRekeyService;
use matrixcreate\contentiqimporter\services\ImageImportService;

echo "\nRe-key — which stored keys may change\n";

$notBefore = '2026-12-25T10:00:00+00:00';
$late      = new DateTime('2026-12-25T11:00:00+00:00');
$early     = new DateTime('2026-12-25T09:59:59+00:00');

check('rekey: a copy from exactly not_before is new enough', true, AssetRekey::isNewEnough($notBefore, new DateTime($notBefore)));
check('rekey: a copy one second older is not', false, AssetRekey::isNewEnough($notBefore, $early));
check('rekey: zones are compared as moments (10:30 +01:00 is 09:30 UTC)', false, AssetRekey::isNewEnough($notBefore, new DateTime('2026-12-25T10:30:00+01:00')));
check('rekey: a copy with no date is refused', false, AssetRekey::isNewEnough($notBefore, null));
check('rekey: a pair with no not_before is refused', false, AssetRekey::isNewEnough(null, $late));
check('rekey: a not_before with no zone is refused', false, AssetRekey::isNewEnough('2026-12-25T10:00:00', $late));
check('rekey: a not_before that is not a date is refused', false, AssetRekey::isNewEnough('yesterday', $late));
check('rekey: an answer with no moved list is unusable', null, AssetRekey::pairs(['schema_version' => '1.12.0']));

// Fake table: key => [row, date]. Returns [counts, final keys by row id].
$rekey = function (array $keys, array $pairs, array $dates = [], array $owners = [], bool $dryRun = false, ?int $throwOn = null): array {
    $rows = [];

    foreach ($keys as $i => $key) {
        $rows[$i + 1] = ['id' => $i + 1, 'element_id' => 100 + $i + 1, 'image_key' => $key];
    }

    $counts = AssetRekey::apply(
        $pairs,
        function (string $key) use (&$rows): ?array {
            foreach ($rows as $row) {
                // Case-insensitive, as MySQL's default collation is.
                if (strcasecmp($row['image_key'], $key) === 0) {
                    return $row;
                }
            }

            return null;
        },
        fn (array $row): bool => $owners[$row['id']] ?? true,
        fn (int $elementId) => array_key_exists($elementId, $dates) ? $dates[$elementId] : new DateTime('2026-12-25T11:00:00+00:00'),
        function (int $rowId, string $to) use (&$rows, $throwOn): void {
            if ($rowId === $throwOn) {
                throw new RuntimeException('duplicate key');
            }

            $rows[$rowId]['image_key'] = $to;
        },
        $dryRun,
    );

    return [$counts, array_column($rows, 'image_key')];
};
$pair = fn (string $from, string $to) => ['from' => $from, 'to' => $to, 'not_before' => '2026-12-25T10:00:00+00:00'];

check('rekey: a stored from is renamed to to', [['rekeyed' => 1, 'failed' => 0], ['1/2/a.jpg']], $rekey(['1/1/a.jpg'], [$pair('1/1/a.jpg', '1/2/a.jpg')]));
check('rekey: to already stored leaves both', ['1/1/a.jpg', '1/2/a.jpg'], $rekey(['1/1/a.jpg', '1/2/a.jpg'], [$pair('1/1/a.jpg', '1/2/a.jpg')])[1]);
check('rekey: an older copy keeps its key', ['1/1/a.jpg'], $rekey(['1/1/a.jpg'], [$pair('1/1/a.jpg', '1/2/a.jpg')], [101 => $early])[1]);
check('rekey: a copy with no element or date keeps its key', ['1/1/a.jpg'], $rekey(['1/1/a.jpg'], [$pair('1/1/a.jpg', '1/2/a.jpg')], [101 => null])[1]);
check('rekey: a row that does not own its element is left', ['1/1/a.jpg'], $rekey(['1/1/a.jpg'], [$pair('1/1/a.jpg', '1/2/a.jpg')], [], [1 => false])[1]);
check('rekey: a key differing only in case is another file', ['1/1/A.jpg'], $rekey(['1/1/A.jpg'], [$pair('1/1/a.jpg', '1/2/a.jpg')])[1]);
check('rekey: two old keys for one file: the second sees to stored', ['1/3/a.jpg', '1/2/a.jpg'], $rekey(['1/1/a.jpg', '1/2/a.jpg'], [$pair('1/1/a.jpg', '1/3/a.jpg'), $pair('1/2/a.jpg', '1/3/a.jpg')])[1]);
check('rekey: a dry run writes nothing', ['1/1/a.jpg'], $rekey(['1/1/a.jpg'], [$pair('1/1/a.jpg', '1/2/a.jpg')], [], [], true)[1]);
check('rekey: one failed write is counted and the rest carry on', [['rekeyed' => 1, 'failed' => 1], ['1/1/a.jpg', '1/9/b.jpg']], $rekey(['1/1/a.jpg', '1/1/b.jpg'], [$pair('1/1/a.jpg', '1/9/a.jpg'), $pair('1/1/b.jpg', '1/9/b.jpg')], [], [], false, 1));
check('rekey: a to longer than the column is skipped', ['1/1/a.jpg'], $rekey(['1/1/a.jpg'], [$pair('1/1/a.jpg', '1/2/' . str_repeat('x', 260))])[1]);

echo "\nRe-key — AssetRekeyService\n";

$prevPlugin = \matrixcreate\contentiqimporter\ContentIQImporter::$plugin;
$prevApp    = \Craft::$app;

$assetDb = new class {
    public bool $noNoteColumns = false;

    public function columnExists(string $table, string $column): bool
    {
        return !$this->noNoteColumns;
    }

    public function createCommand(): object
    {
        return new class($this) {
            private array $_update = [];

            public function __construct(private object $db)
            {
            }

            public function update(string $table, array $values, array $where): static
            {
                $this->_update = [$table, $values, $where];

                return $this;
            }

            public function execute(): int
            {
                [$table, $values, $where] = $this->_update;

                if ($this->db->noNoteColumns && array_key_exists('rekeyed_key', $values)) {
                    throw new RuntimeException('Unknown column rekeyed_key');
                }

                $column = array_key_first($where);

                foreach (\craft\db\Query::$tables[$table] as &$row) {
                    if ($row[$column] == $where[$column]) {
                        $row = array_merge($row, $values);
                    }
                }

                return 1;
            }
        };
    }
};
\Craft::$app = new class($assetDb) {
    public function __construct(private object $db)
    {
    }

    public function getDb(): object
    {
        return $this->db;
    }
};

$rekeyApi = new class {
    public array $response = [];
    /** @var array<int, array> answers given before $response, in order */
    public array $first = [];
    public int $calls = 0;

    public function fetchMovedAssets(): array
    {
        $this->calls++;

        return array_shift($this->first) ?? $this->response;
    }
};
\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = (object)['api' => $rekeyApi];
$rekeyService = new AssetRekeyService();
$waits = [];
$rekeyService->wait = function (int $seconds) use (&$waits): void {
    $waits[] = $seconds;
};
$answer       = fn (bool $success, int $status, $data = null, bool $configured = true) => ['configured' => $configured, 'success' => $success, 'status' => $status, 'data' => $data, 'error' => null, 'retryAfter' => null];

$rekeyApi->response = $answer(false, 404);
check('rekey service: an older ContentiQ (404) is silent', null, $rekeyService->run());
$rekeyApi->response = $answer(false, 0, null, false);
check('rekey service: an unconfigured API is silent', null, $rekeyService->run());
$rekeyApi->response = $answer(false, 500);
check('rekey service: any other failure is one warning', AssetRekeyService::WARNING, $rekeyService->run());
$rekeyApi->response = $answer(false, 429);
check('rekey service: too many requests is a warning too', AssetRekeyService::WARNING, $rekeyService->run());
$rekeyApi->response = $answer(true, 200, ['nope' => true]);
check('rekey service: a malformed answer is a warning', AssetRekeyService::WARNING, $rekeyService->run());
// One retry for a failure that may pass: [first answer, second] → [result, calls, waits].
$retry = function (array $first, array $second) use ($rekeyApi, $rekeyService, &$waits): array {
    $rekeyApi->first    = [$first];
    $rekeyApi->response = $second;
    $rekeyApi->calls    = 0;
    $waits              = [];

    return [$rekeyService->run(), $rekeyApi->calls, $waits];
};
$good = $answer(true, 200, ['moved' => []]);
check('rekey service: a 429 waits Retry-After, at most 10s, and asks again', [null, 2, [10]], $retry(['retryAfter' => 45] + $answer(false, 429), $good));
check('rekey service: a shorter Retry-After is kept', [null, 2, [3]], $retry(['retryAfter' => 3] + $answer(false, 429), $good));
check('rekey service: a timeout or connection error waits 2s and asks again', [null, 2, [2]], $retry($answer(false, 0), $good));
check('rekey service: a 5xx asks again', [null, 2, [2]], $retry($answer(false, 503), $good));
check('rekey service: two failures give the one warning, after one retry only', [AssetRekeyService::WARNING, 2, [2]], $retry($answer(false, 500), $answer(false, 500)));
check('rekey service: a 401 is not retried', [AssetRekeyService::WARNING, 1, []], $retry($answer(false, 401), $good));
check('rekey service: a 404 is not retried', [null, 1, []], $retry($answer(false, 404), $good));
check('rekey warning: the words', 'Couldn’t check ContentiQ for moved or renamed files. Any that moved may have been imported again as a second copy.', AssetRekeyService::WARNING);
$rekeyApi->first = [];
$rekeyApi->calls = 0;
check('rekey service: a dry run neither asks nor writes', [null, 0], [$rekeyService->run(true), $rekeyApi->calls]);

\craft\db\Query::$tables['{{%contentiq_asset_syncs}}'] = [
    ['id' => 1, 'element_id' => 901, 'image_key' => '1/1/new.jpg'],
    ['id' => 2, 'element_id' => 902, 'image_key' => '1/1/old.jpg'],
    ['id' => 3, 'element_id' => 903, 'image_key' => '1/1/shared.jpg'],
    ['id' => 4, 'element_id' => 903, 'image_key' => '1/1/sharer.jpg'],
    ['id' => 5, 'element_id' => 999, 'image_key' => '1/1/gone.jpg'],
];
\craft\elements\Asset::$store = [];
\craft\elements\Asset::make(901, 'new.jpg', 5, '2026-12-25T11:00:00+00:00');
\craft\elements\Asset::make(902, 'old.jpg', 5, '2026-12-25T09:00:00+00:00');
\craft\elements\Asset::make(903, 'shared.jpg', 5, '2026-12-25T11:00:00+00:00');
$rekeyApi->response = $answer(true, 200, ['moved' => [
    $pair('1/1/new.jpg', '1/2/new.jpg'),
    $pair('1/1/old.jpg', '1/2/old.jpg'),
    $pair('1/1/sharer.jpg', '1/2/sharer.jpg'),
    $pair('1/1/gone.jpg', '1/2/gone.jpg'),
]]);
check('rekey service: success is silent', null, $rekeyService->run());
check(
    'rekey service: only the new enough, owned, live copy is renamed (by the ELEMENT date)',
    ['1/2/new.jpg', '1/1/old.jpg', '1/1/shared.jpg', '1/1/sharer.jpg', '1/1/gone.jpg'],
    array_column(\craft\db\Query::$tables['{{%contentiq_asset_syncs}}'], 'image_key'),
);

// ---- A second move (the re-key note) -----------------------------------------
$syncs = '{{%contentiq_asset_syncs}}';
$move  = function (string $from, string $to, string $notBefore) use ($rekeyApi, $rekeyService, $answer): ?string {
    $rekeyApi->response = $answer(true, 200, ['moved' => [['from' => $from, 'to' => $to, 'not_before' => $notBefore]]]);

    return $rekeyService->run();
};
$copy = function (array $extra = []) use ($syncs): void {
    \craft\db\Query::$tables[$syncs] = [$extra + ['id' => 1, 'element_id' => 950, 'image_key' => '1/1/a.jpg']];
    \craft\elements\Asset::$store = [];
    \craft\elements\Asset::make(950, 'a.jpg', 5, '2026-12-25T09:00:00+00:00');
};
$row   = fn () => \craft\db\Query::$tables[$syncs][0];
$key   = fn () => $row()['image_key'];
$early = '2026-12-25T08:00:00+00:00';
$later = '2026-12-25T10:00:00+00:00';

$copy();
$move('1/1/a.jpg', '1/2/a.jpg', $early);
check('second move: the first re-key writes the note with the key', ['1/2/a.jpg', '1/2/a.jpg', 950], [$key(), $row()['rekeyed_key'] ?? null, $row()['rekeyed_element_id'] ?? null]);
$move('1/2/a.jpg', '1/3/a.jpg', $later);
check('second move: move, sync, move, sync — still the one copy, re-keyed', [1, '1/3/a.jpg'], [count(\craft\db\Query::$tables[$syncs]), $key()]);
$move('1/3/a.jpg', '1/1/a.jpg', $later);
$move('1/1/a.jpg', '1/4/a.jpg', $later);
check('second move: A to B to A to C with a sync between each keeps the copy', [1, '1/4/a.jpg'], [count(\craft\db\Query::$tables[$syncs]), $key()]);

$copy();
$move('1/1/a.jpg', '1/2/a.jpg', $later);
check('second move: with no note an older copy keeps its key', '1/1/a.jpg', $key());
$copy(['rekeyed_key' => '1/1/a.jpg', 'rekeyed_element_id' => 949]);
$move('1/1/a.jpg', '1/2/a.jpg', $later);
check('second move: a note for another element does not count', '1/1/a.jpg', $key());
$copy(['rekeyed_key' => '1/0/a.jpg', 'rekeyed_element_id' => 950]);
$move('1/1/a.jpg', '1/2/a.jpg', $later);
check('second move: a note for another key does not count', '1/1/a.jpg', $key());

$noted = ['rekeyed_key' => '1/1/a.jpg', 'rekeyed_element_id' => 950];
$copy($noted);
\craft\elements\Asset::$store = [];
$move('1/1/a.jpg', '1/2/a.jpg', $later);
check('second move: a note does not revive a missing element', '1/1/a.jpg', $key());
$copy($noted);
\craft\db\Query::$tables[$syncs][] = ['id' => 0, 'element_id' => 950, 'image_key' => '1/1/older.jpg'];
$move('1/1/a.jpg', '1/2/a.jpg', $later);
check('second move: a note does not make a row the owner', '1/1/a.jpg', $key());
$copy($noted);
\craft\db\Query::$tables[$syncs][] = ['id' => 2, 'element_id' => 951, 'image_key' => '1/2/a.jpg'];
$move('1/1/a.jpg', '1/2/a.jpg', $later);
check('second move: a note does not take a key already stored', '1/1/a.jpg', $key());

$copy();
$assetDb->noNoteColumns = true;
\craft\db\Query::$missingColumns = ['rekeyed_key', 'rekeyed_element_id'];
$warning = $move('1/1/a.jpg', '1/2/a.jpg', $early);
check('note not writable (no columns yet): the key is still written, no warning', ['1/2/a.jpg', null, false], [$key(), $warning, array_key_exists('rekeyed_key', $row())]);
$move('1/2/a.jpg', '1/3/a.jpg', $later);
check('note not readable: the date rule, no warning', '1/2/a.jpg', $key());
$assetDb->noNoteColumns = false;
\craft\db\Query::$missingColumns = [];

$chainRows = ['1/1/a.jpg', '1/2/b.jpg'];
check('chain: a key some pair arrives at is not moved on', ['1/1/a.jpg', '1/3/b.jpg'], $rekey($chainRows, [$pair('1/1/b.jpg', '1/1/a.jpg'), $pair('1/1/a.jpg', '1/9/a.jpg'), $pair('1/2/b.jpg', '1/3/b.jpg')])[1]);

// The other writer of the row: a change of element drops the note.
$upsert = new ReflectionMethod(\matrixcreate\contentiqimporter\services\ImageImportService::class, '_upsertAssetMap');
$upsert->setAccessible(true);
$copy($noted);
$upsert->invoke(new \matrixcreate\contentiqimporter\services\ImageImportService(), '1/1/a.jpg', 960);
check('upsert: a new element clears the note', [960, null, null], [$row()['element_id'], $row()['rekeyed_key'], $row()['rekeyed_element_id']]);
$copy();
$assetDb->noNoteColumns = true;
$upsert->invoke(new \matrixcreate\contentiqimporter\services\ImageImportService(), '1/1/a.jpg', 960);
check('upsert: with no note columns yet it names none', [960, false], [$row()['element_id'], array_key_exists('rekeyed_key', $row())]);
$assetDb->noNoteColumns = false;

// Migration, Install and schemaVersion.
if (!class_exists('craft\db\Migration', false)) {
    eval('namespace craft\db; class Migration {
        public object $db; public array $added = [];
        public function string(int $length) { return new class { public function null() { return $this; } public function after($c) { return $this; } }; }
        public function integer() { return $this->string(0); }
        public function addColumn($table, $column, $type) { $this->added[] = $column; $this->db->columns[] = $column; }
    }');
}
require_once __DIR__ . '/../src/migrations/m261225_000001_add_rekey_note_to_asset_syncs.php';
$migration = new \matrixcreate\contentiqimporter\migrations\m261225_000001_add_rekey_note_to_asset_syncs();
$migration->db = new class {
    public array $columns = [];
    public function columnExists($table, $column): bool { return in_array($column, $this->columns, true); }
};
$migration->safeUp();
$migration->safeUp();
check('migration: adds the two note columns, once', ['rekeyed_key', 'rekeyed_element_id'], $migration->added);
$installSrc = file_get_contents(__DIR__ . '/../src/migrations/Install.php');
check('migration: a fresh install has them too', true, str_contains($installSrc, "'rekeyed_key'        => \$this->string(255)->null()") && str_contains($installSrc, "'rekeyed_element_id' => \$this->integer()->null()"));
check('migration: schemaVersion is raised so craft up runs it', true, str_contains(file_get_contents(__DIR__ . '/../src/ContentIQImporter.php'), "\$schemaVersion = '1.8.0'"));

$stageSrc = file_get_contents(__DIR__ . '/../src/jobs/StageRunJob.php');
$olderAt  = strpos($stageSrc, '$older !== null');
$rekeyAt  = strpos($stageSrc, 'assetRekey->run(');
check('rekey: StageRunJob runs it after the older-run check, before planning pages and globals', true, $olderAt < $rekeyAt && $rekeyAt < strpos($stageSrc, 'planner->plan('));
check('rekey: ...in a try of its own', true, (bool)preg_match('/try \{\s*\$rekeyWarning = \$plugin->assetRekey->run\([^\n]*\n\s*\} catch \(Throwable/', $stageSrc));
check('rekey: the deprecated console import runs it too', true, str_contains(file_get_contents(__DIR__ . '/../src/console/controllers/ImportController.php'), 'assetRekey->run($this->dryRun)'));
$cpSrc = file_get_contents(__DIR__ . '/../src/controllers/CpController.php');
check('rekey: the widget sync runs it before importPage()', true, ($a = strpos($cpSrc, 'assetRekey->run(interactive: true)')) !== false && $a < strpos($cpSrc, 'imports->importPage($data, dryRun: false)'));

echo "\nUnsorted files — decisions\n";

$plain = fn (string $s) => trim($s);
check('unsorted: a page-less key', [true, true, false, false], array_map([UnsortedFiles::class, 'isPageLessKey'], ['12/_library/team.jpg', '12/_orphaned/a.jpg', '12/340/team.jpg', 'team.jpg']));
check('unsorted: the folder sits inside assetFolder', 'contentiq/Logos', UnsortedFiles::folderPath('contentiq', 'Logos', $plain));
check('unsorted: no folder goes to Unsorted, never the base folder', ['contentiq/Unsorted', 'contentiq/Unsorted', 'contentiq/Unsorted', 'Unsorted'], [
    UnsortedFiles::folderPath('contentiq', null, $plain),
    UnsortedFiles::folderPath('contentiq', '..', $plain),
    UnsortedFiles::folderPath('contentiq', 'x', fn (string $s) => $s === 'x' ? '' : $s),
    UnsortedFiles::folderPath('', '', $plain),
]);
check('unsorted: a page of the list is read in id order, done ids left out', [[7, 9], 9], (function () {
    $page = UnsortedFiles::readPage(['assets' => [['id' => 9], ['id' => 3], ['id' => 7]], 'next' => 9], 5);

    return [array_column($page['items'], 'id'), $page['next']];
})());
check('unsorted: an item with no id makes the page unusable', null, UnsortedFiles::readPage(['assets' => [['key' => 'k']], 'next' => null], 0));
check('unsorted: the report line', [
    'Unsorted files: 12 imported, 3 already here, 1 failed',
    'Unsorted files: 12 imported',
    'Unsorted files: 3 already here, 1 failed',
    'Unsorted files: none to import',
], [
    UnsortedFiles::reportLine(12, 3, 1), UnsortedFiles::reportLine(12, 0, 0),
    UnsortedFiles::reportLine(0, 3, 1), UnsortedFiles::reportLine(0, 0, 0),
]);
check('unsorted: nothing to report when not asked, or not finished', [null, null], [UnsortedFiles::report(null), UnsortedFiles::report(UnsortedFiles::start())]);
check('unsorted: a list that never arrived does not claim there was nothing', [null, 'No list.'], (function () {
    $report = UnsortedFiles::report(['warning' => 'No list.', 'done' => true] + UnsortedFiles::start());

    return [$report['line'], $report['warning']];
})());

$item  = fn (int $id) => ['id' => $id, 'filename' => "f{$id}.jpg", 'key' => "1/_library/f{$id}.jpg", 'url' => 'x'];
$saved = [];
$run   = UnsortedFiles::runItems(
    UnsortedFiles::start(),
    [$item(1), $item(2), $item(3), $item(4)],
    function (array $i): array {
        return match ($i['id']) {
            1 => ['outcome' => 'imported'],
            2 => ['outcome' => 'here'],
            3 => ['outcome' => 'failed', 'reason' => 'Too big.'],
            4 => throw new RuntimeException('Boom.'),
        };
    },
    function (array $p) use (&$saved): void {
        $saved[] = [$p['after'], $p['current']];
    },
    fn () => false,
);
check('unsorted: counts, names and reasons', [1, 1, 2, ['f3.jpg: Too big.', 'f4.jpg: Boom.'], true], [$run['progress']['imported'], $run['progress']['here'], $run['progress']['failed'], $run['progress']['failures'], $run['complete']]);
check('unsorted: progress is saved before and after each file', [[0, 1], [1, null], [1, 2], [2, null], [2, 3], [3, null], [3, 4], [4, null]], $saved);

$imported = [];
$import   = function (array $i) use (&$imported): array {
    $imported[] = $i['id'];

    return ['outcome' => 'imported'];
};
$none = function (array $p): void {
};
$half = UnsortedFiles::runItems(UnsortedFiles::start(), [$item(1), $item(2)], $import, $none, fn () => true);
check('unsorted: out of time stops after the file in hand', [1, false, [1]], [$half['progress']['after'], $half['complete'], $imported]);
$rest = UnsortedFiles::runItems($half['progress'], UnsortedFiles::readPage(['assets' => [$item(1), $item(2)], 'next' => null], $half['progress']['after'])['items'], $import, $none, fn () => true);
check('unsorted: the next execution carries on with no repeat', [[1, 2], 2, true], [$imported, $rest['progress']['imported'], $rest['complete']]);

$died     = ['current' => 5] + UnsortedFiles::start();
$imported = [];
$again    = UnsortedFiles::runItems($died, [$item(5)], $import, $none, fn () => false);
check('unsorted: a file the worker died on is tried once more', [[5], 0], [$imported, $again['progress']['failed']]);
$imported = [];
$passed   = UnsortedFiles::runItems(['crashes' => 1] + $died, [$item(5), $item(6)], $import, $none, fn () => false);
check('unsorted: ...and passed over the second time, by name', [[6], ['f5.jpg: The import stopped on this file twice.'], 6], [$imported, $passed['progress']['failures'], $passed['progress']['after']]);

$many = UnsortedFiles::runItems(UnsortedFiles::start(), array_map($item, range(1, 60)), fn () => ['outcome' => 'failed', 'reason' => str_repeat('r', 900)], $none, fn () => false);
$manyReport = UnsortedFiles::report(['done' => true] + $many['progress']);
check('unsorted: failures past the cap are counted and said so, and run.state stays small', [60, 51, '10 more failed. The Craft log names them.', true], [$many['progress']['failed'], count($manyReport['failures']), $manyReport['failures'][50], strlen(json_encode($many['progress'])) < 30000]);

echo "\nUnsorted files — ImageImportService\n";

$images = new ImageImportService();
$setPrivate = function (object $object, array $values): void {
    foreach ($values as $name => $value) {
        (new ReflectionProperty($object, $name))->setValue($object, $value);
    }
};
$pageFolder     = new \craft\models\VolumeFolder(10);
$unsortedFolder = new \craft\models\VolumeFolder(20);

$moves = [];
$assetsService = new class($moves) {
    public array $moves = [];
    public bool $succeeds = true;

    public function __construct(array $moves)
    {
    }

    public function moveAsset($asset, $folder): bool
    {
        if (!$this->succeeds) {
            return false;
        }

        $this->moves[]   = [$asset->id, $folder->id];
        $asset->folderId = $folder->id;

        return true;
    }
};
$assetsService->moves = [];
$craftApp = new class($assetsService) {
    public function __construct(private object $assets)
    {
    }

    public function getAssets(): object
    {
        return $this->assets;
    }
};
\Craft::$app = $craftApp;
$assetsService->succeeds = true;

$useFolder = function (\craft\models\VolumeFolder $folder, bool $relocate) use ($images, $setPrivate): void {
    // No page is locked here, so there is no gallery to leave alone.
    $setPrivate($images, ['_volume' => new \craft\models\Volume(1), '_folder' => $folder, '_relocate' => $relocate, '_legacyFolderPath' => null, '_lockedGalleries' => []]);
};
$file = fn (string $key) => ['key' => $key, 'url' => 'http://127.0.0.1/' . basename($key), 'filename' => basename($key)];
$assetRows = fn (array $rows) => \craft\db\Query::$tables['{{%contentiq_asset_syncs}}'] = $rows;

\craft\elements\Asset::$store = [];
$assetRows([['id' => 1, 'element_id' => 901, 'image_key' => '1/_library/team.jpg'], ['id' => 2, 'element_id' => 902, 'image_key' => '1/340/hero.jpg']]);
\craft\elements\Asset::make(901, 'team.jpg', 10);
\craft\elements\Asset::make(902, 'hero.jpg', 30);

// The page pass, sitemap strategy.
$useFolder($pageFolder, true);
$images->importFromField($file('1/_library/team.jpg'));
check('no thrash: the page pass leaves a page-less file where it is', [], $assetsService->moves);
$images->importFromField($file('1/340/hero.jpg'));
check('no thrash: a page file still moves to its page folder', [[902, 10]], $assetsService->moves);

// First sync with Unsorted on, then a second identical sync.
$assetsService->moves = [];
$useFolder($unsortedFolder, false);
$first = $images->importUnfiled($file('1/_library/team.jpg'), true);
check('unsorted: a file already here by key is moved to where ContentiQ places it, not downloaded', [[[901, 20]], true, true], [$assetsService->moves, $first['reused'], $first['relocated']]);
$assetsService->moves = [];
$useFolder($pageFolder, true);
$images->importFromField($file('1/_library/team.jpg'));
$useFolder($unsortedFolder, false);
$images->importUnfiled($file('1/_library/team.jpg'), true);
check('no thrash: the second identical sync moves nothing', [], $assetsService->moves);

\craft\elements\Asset::$store[901]->folderId = 10;
\craft\elements\Asset::$store[901]->volumeId = 7;
$images->importUnfiled($file('1/_library/team.jpg'), true);
check('unsorted: a file in another volume is never moved across', [], $assetsService->moves);
\craft\elements\Asset::$store[901]->volumeId = 1;
$assetsService->succeeds = false;
$stuck = $images->importUnfiled($file('1/_library/team.jpg'), true);
check('unsorted: a refused move is said, and the file still counts as here', [true, '“team-jpg” couldn’t be moved to its folder.'], [$stuck['reused'], $stuck['warning']]);
$assetsService->succeeds = true;
$assetRows([['id' => 3, 'element_id' => 902, 'image_key' => '1/340/hero.jpg']]);
\craft\elements\Asset::$store[902]->folderId = 10;
$images->importUnfiled($file('1/340/hero.jpg'), true);
check('unsorted: a key that is not page-less is never moved by this pass', [], $assetsService->moves);

// Adoption by filename: a same-named asset nothing claims, in the target folder.
$assetRows([]);
\craft\elements\Asset::$store = [];
// The stub sanitiser turns "logo.png" into "logo-png".
\craft\elements\Asset::make(950, 'logo-png', 20);
$useFolder($unsortedFolder, false);
$adopted = $images->importFromField($file('1/_library/logo.png'), true);
check('control: the page path would adopt the same-named asset', 950, $adopted['id']);
$none950 = $images->importUnfiled($file('1/_library/logo.png'), true);
check('unsorted: never adopts a same-named asset; it goes to download (refused here)', [null, []], [$none950, \craft\db\Query::$tables['{{%contentiq_asset_syncs}}']]);
check('unsorted: a refused download says why', 'Its download address isn’t allowed.', $images->getLastError());

$unfiledSrc = substr($imageImportServiceSource = file_get_contents(__DIR__ . '/../src/services/ImageImportService.php'), strpos($imageImportServiceSource, 'public function importUnfiled('), 400);
check('unsorted: the page files\' size limits and no other (no override, no Craft upload limit)', [true, false], [
    str_contains($unfiledSrc, '$this->_importAsset($item, false, $isImage, unfiled: true);'),
    str_contains($imageImportServiceSource . file_get_contents(__DIR__ . '/../src/services/ImportService.php'), '->maxUploadFileSize'),
]);

echo "\nUnsorted files — ImportService::importUnsortedFile()\n";

$fakeImages = new class {
    public array $calls = [];
    public ?array $result = ['id' => 1, 'reused' => false, 'warning' => null];

    public function setAllowPrivateAssetUrls($v): void {}
    public function setMaxVideoBytes($v): void {}
    public function prepare($volume, $path): void { $this->calls[] = ['images', $volume, $path]; }
    public function prepareDocuments($volume, $path): void { $this->calls[] = ['documents', $volume, $path]; }
    public function importUnfiled($item, $isImage): ?array { $this->calls[] = ['import', $isImage]; return $this->result; }
    public function getLastError(): ?string { return '“exe” is not an allowed file extension.'; }
};
\Craft::$app = new class {
    public function getConfig(): object
    {
        return new class {
            public function getConfigFromFile(string $name): array { return []; }
                    };
    }
};
\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = (object)['images' => $fakeImages];
$imports = new \matrixcreate\contentiqimporter\services\ImportService();

$outcome = $imports->importUnsortedFile(['key' => '1/_library/a.jpg', 'url' => 'u', 'mime' => 'image/jpeg', 'folder' => 'Logos']);
check('unsorted: flat strategy (the default) still files under assetFolder/{folder}, ', ['imported', [['images', 'images', 'contentiq/logos'], ['import', true]]], [$outcome['outcome'], $fakeImages->calls]);
$fakeImages->calls = [];
$fakeImages->result = null;
$outcome = $imports->importUnsortedFile(['key' => '1/_library/a.exe', 'url' => 'u', 'mime' => 'application/x-msdownload', 'folder' => 'Unsorted']);
check('unsorted: a non-image goes to the documents volume; a refused one carries Craft\'s reason', [['documents', 'documents', 'contentiq/unsorted'], 'failed', '“exe” is not an allowed file extension.'], [$fakeImages->calls[0], $outcome['outcome'], $outcome['reason']]);
check('unsorted: an item with no key is refused (it would be copied every time)', 'failed', $imports->importUnsortedFile(['url' => 'u'])['outcome']);

echo "\nUnsorted files — the queue jobs\n";

$jobRuns = new class extends \matrixcreate\contentiqimporter\services\SyncRunService {
    public string $step = 'unsorted';
    public array $options = ['unsorted' => true];
    public array $state = [];
    public array $log = [];
    public ?array $finished = null;

    public function loadRun(int $id): SyncRun
    {
        return new SyncRun($id, 'api', 'finalising', $this->step, 'pending', $this->options, $this->state, null, null, null, null, 0, 0, null, null);
    }
    public function getState(int $id): array { return $this->state; }
    public function setState(int $id, array $state): void { $this->state = $state; }
    public function touch(int $id): void { $this->log[] = 'touch'; }
    public function advance(int $id, string $phase, ?string $step = null): void { $this->step = (string)$step; }
    public function setQueueJobId(int $id, ?int $jobId): void {}
    public function fail(int $id, string $error): void { $this->log[] = 'FAIL ' . $error; }
    public function pagesToLock(int $id): array { return []; }
    public function setImageCount(int $id, int $count): void {}
    public function finish(int $id, string $status, array $result): void { $this->finished = [$status, $result]; }
};
$jobApi = new class {
    public array $pages = [];
    public array $asked = [];

    public function fetchUnfiledAssets(int $after): array
    {
        $this->asked[] = $after;
        $next = array_shift($this->pages);

        if ($next instanceof Throwable) {
            throw $next;
        }

        return $next + ['configured' => true, 'success' => false, 'status' => 0, 'data' => null, 'error' => null, 'retryAfter' => null];
    }
};
$jobImports = new class {
    public array $ids = [];

    public function importUnsortedFile(array $item): array
    {
        $this->ids[] = $item['id'];

        return ['outcome' => 'imported', 'reason' => null, 'warning' => null];
    }
};
\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = (object)[
    'syncRuns' => $jobRuns,
    'api'      => $jobApi,
    'imports'  => $jobImports,
    'images'   => new class {
        public function forgetLockedGalleries(): void {}
    },
    'locks'    => new class {
        public function relockGlobals($m = null): void {}
    },
];
\Craft::$app = new class {
    public object $config;
    public function __construct()
    {
        $this->config = new class {
            public function getConfigFromFile(string $name): array { return []; }
        };
    }
    public function getMutex(): object
    {
        return new class {
            public function acquire($name, $timeout = 0): bool { return true; }
            public function release($name): void {}
        };
    }
};
$queue = new stdClass();
$execute = function (object $job) use ($queue): void {
    $job->execute($queue);
};
$resetJob = function (array $pages) use ($jobRuns, $jobApi, $jobImports): void {
    $jobRuns->step = 'unsorted';
    $jobRuns->state = [];
    $jobRuns->log = [];
    $jobApi->pages = $pages;
    $jobApi->asked = [];
    $jobImports->ids = [];
    \craft\helpers\Queue::$pushed = [];
};
$ok = fn (array $assets, ?int $next) => ['success' => true, 'status' => 200, 'data' => ['assets' => $assets, 'next' => $next]];
$pushed = fn () => array_map(fn ($j) => (new ReflectionClass($j))->getShortName(), \craft\helpers\Queue::$pushed);

$resetJob([$ok([$item(1), $item(2)], 2), $ok([$item(3)], null)]);
$execute(new UnsortedFilesJob(['runId' => 7]));
check('job: one execution takes one page, saves the cursor and pushes itself', [[0], [1, 2], 2, ['UnsortedFilesJob'], 'unsorted'], [$jobApi->asked, $jobImports->ids, $jobRuns->state['unsorted']['after'], $pushed(), $jobRuns->step]);
check('job: the run is touched per file', 3, count(array_keys($jobRuns->log, 'touch')));
$execute(new UnsortedFilesJob(['runId' => 7]));
check('job: the last page hands on to the report', [[0, 2], [1, 2, 3], 'report', ['UnsortedFilesJob', 'FinaliseRunJob'], 3, true], [$jobApi->asked, $jobImports->ids, $jobRuns->step, $pushed(), $jobRuns->state['unsorted']['imported'], $jobRuns->state['unsorted']['done']]);

$resetJob([['status' => 404]]);
$execute(new UnsortedFilesJob(['runId' => 7]));
check('job: an older ContentiQ is said plainly, and the report follows', ['report', 'Unsorted files weren’t imported. This version of ContentiQ can’t send them.', ['FinaliseRunJob']], [$jobRuns->step, $jobRuns->state['unsorted']['warning'], $pushed()]);

$resetJob([new Error('anything at all')]);
$execute(new UnsortedFilesJob(['runId' => 7]));
check('job: whatever is thrown, the run is not failed and the report follows', ['report', ['FinaliseRunJob'], ['touch']], [$jobRuns->step, $pushed(), $jobRuns->log]);

$resetJob([['status' => 429, 'retryAfter' => 1]]);
$execute(new UnsortedFilesJob(['runId' => 7]));
check('job: too many requests waits and asks again, keeping its place', ['unsorted', 1, ['UnsortedFilesJob']], [$jobRuns->step, $jobRuns->state['unsorted']['rateLimits'], $pushed()]);

$resetJob([$ok([], 0)]);
$execute(new UnsortedFilesJob(['runId' => 7]));
check('job: a cursor that does not move ends the pass', ['report', ['FinaliseRunJob']], [$jobRuns->step, $pushed()]);

$resetJob([]);
$jobRuns->step  = 'report';
$jobRuns->state = ['unsorted' => ['done' => true]];
$execute(new UnsortedFilesJob(['runId' => 7]));
check('job: re-delivered after finishing, it only re-pushes the report', [[], ['FinaliseRunJob']], [$jobApi->asked, $pushed()]);

// FinaliseRunJob around it.
\craft\db\Query::$tables['{{%contentiq_sync_pages}}'] = [];
$resetJob([]);
$jobRuns->step = 'lock';
$execute(new FinaliseRunJob(['runId' => 7]));
check('finalise: asked for, it hands over after lock and does not report yet', ['unsorted', ['UnsortedFilesJob'], null], [$jobRuns->step, $pushed(), $jobRuns->finished]);

$resetJob([]);
$jobRuns->step = 'lock';
$jobRuns->options = [];
$execute(new FinaliseRunJob(['runId' => 7]));
check('finalise: not asked for, nothing about Unsorted is touched', [[], [], null, 'success'], [$pushed(), $jobRuns->state['unsorted'] ?? [], $jobRuns->finished[1]['unsorted'], $jobRuns->finished[0]]);

$resetJob([]);
$jobRuns->finished = null;
$jobRuns->step    = 'report';
$jobRuns->options = ['unsorted' => true];
$jobRuns->state   = ['rekeyWarning' => AssetRekeyService::WARNING, 'unsorted' => ['done' => true, 'imported' => 12, 'here' => 3, 'failed' => 1, 'failures' => ['a.exe: Refused.']] + UnsortedFiles::start()];
$execute(new FinaliseRunJob(['runId' => 7]));
check('finalise: the report carries the line, the failure and the re-key warning', ['warnings', 'Unsorted files: 12 imported, 3 already here, 1 failed', ['a.exe: Refused.'], AssetRekeyService::WARNING], [$jobRuns->finished[0], $jobRuns->finished[1]['unsorted']['line'], $jobRuns->finished[1]['unsorted']['failures'], $jobRuns->finished[1]['rekeyWarning']]);

$resetJob([]);
$jobRuns->finished = null;
$jobRuns->step    = 'report';
$jobRuns->options = [];
$jobRuns->state   = ['replacedWarning' => AssetRekeyService::REPLACED_WARNING];
$execute(new FinaliseRunJob(['runId' => 7]));
check('finalise: the replaced-file warning is on the report and marks the run', ['warnings', AssetRekeyService::REPLACED_WARNING], [$jobRuns->finished[0], $jobRuns->finished[1]['replacedWarning']]);

$syncTwig = file_get_contents(__DIR__ . '/../src/templates/_cp/sync.twig');
check('consent: the box is never pre-ticked and the browser may not restore it', true, str_contains($syncTwig, '<input type="checkbox" id="contentiq-unsorted-cb" autocomplete="off">'));
check('consent: the console flag is off by default', true, str_contains(file_get_contents(__DIR__ . '/../src/console/controllers/SyncController.php'), 'public bool $unsorted = false;'));

\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = $prevPlugin;
\Craft::$app = $prevApp;

// -----------------------------------------------------------------------------
// Review fixes (1.48.0): stalled runs, list items, the sidebar's re-key, the
// selection hint, consent, the job's guards and the asset + key transaction.
// -----------------------------------------------------------------------------
require_once __DIR__ . '/fixtures/craft-web-stubs.php';
require_once __DIR__ . '/../src/jobs/StageRunJob.php';
require_once __DIR__ . '/../src/controllers/CpController.php';
require_once __DIR__ . '/../src/console/controllers/SyncController.php';

use matrixcreate\contentiqimporter\console\controllers\SyncController;
use matrixcreate\contentiqimporter\controllers\CpController;

echo "\nStalled at the Unsorted files — the run is finished, never failed\n";

$stallRuns = new class extends \matrixcreate\contentiqimporter\services\SyncRunService {
    /** @var array<int, array> id => phase, step, state, heartbeat */
    public array $runs = [];
    public array $failed = [];
    public array $finished = [];
    public array $created = [];
    public bool $queued = false;

    public function loadRun(int $id): ?SyncRun
    {
        $r = $this->runs[$id] ?? null;

        return $r === null ? null : new SyncRun($id, 'api', $r['phase'], $r['step'], $r['status'] ?? 'pending', ['unsorted' => true], $r['state'], null, null, $r['heartbeat'], 5, 0, 0, null, null);
    }
    public function hasActiveRun(): ?SyncRun
    {
        foreach ($this->runs as $id => $r) {
            if (!in_array($r['phase'], ['done', 'failed'], true)) {
                return $this->loadRun($id);
            }
        }

        return null;
    }
    public function hasQueuedJob(?int $queueJobId): bool { return $this->queued; }
    public function getState(int $id): array { return $this->runs[$id]['state']; }
    public function setState(int $id, array $state): void { $this->runs[$id]['state'] = $state; }
    public function advance(int $id, string $phase, ?string $step = null): void { $this->runs[$id]['phase'] = $phase; $this->runs[$id]['step'] = $step; }
    public function setImageCount(int $id, int $count): void {}
    public function setQueueJobId(int $id, ?int $jobId): void {}
    public function counts(int $id): array { return []; }
    public function fail(int $id, string $error): void { $this->failed[] = $id; $this->runs[$id]['phase'] = 'failed'; }
    public function finish(int $id, string $status, array $result): void
    {
        $this->finished[$id] = [$status, $result];
        $this->runs[$id]['phase']  = 'done';
        $this->runs[$id]['status'] = $status;
    }
    public function createRun(string $source, array $options, ?int $importedBy, string $filename): SyncRun
    {
        $this->created[] = $options;

        return new SyncRun(99, $source, 'staging', null, 'pending', $options, [], null, null, null, null, 0, 0, null, null);
    }
};
$relocks = new class {
    public int $count = 0;
    public function relockGlobals($message = null): void { $this->count++; }
};
$body = new class {
    public array $params = [];
    public function getBodyParam(string $name, $default = null) { return $this->params[$name] ?? $default; }
    public function getRequiredQueryParam(string $name) { return 1; }
};
$stallLock = new class {
    public bool $free = true;
    public array $log = [];
    public function acquire($name, $timeout = 0): bool { $this->log[] = ['acquire', $name, $timeout]; return $this->free; }
    public function release($name): void { $this->log[] = ['release', $name]; }
};
\Craft::$app = new class($body, $stallLock) {
    public object $config;
    public function __construct(private object $request, private object $lock)
    {
        $this->config = new class {
            public function getConfigFromFile(string $name): array { return []; }
        };
    }
    public function getRequest(): object { return $this->request; }
    public function getMutex(): object { return $this->lock; }
    public function getUser(): object { return new class { public function getId(): int { return 1; } }; }
};
\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = new class($stallRuns, $relocks) {
    public function __construct(public object $syncRuns, public object $locks) {}
    public function getSettings(): object { return (object)['contentiqUrl' => 'https://ciq.test', 'apiKey' => 'k']; }
};
\craft\db\Query::$tables['{{%contentiq_sync_pages}}'] = [];

$old   = '2000-01-01 00:00:00';
$fresh = gmdate('Y-m-d H:i:s');
$stall = function (?string $step, array $state = [], ?string $heartbeat = null) use ($stallRuns, $stallLock, $relocks, $body, $old): void {
    $stallLock->free     = true;
    $stallLock->log      = [];
    $stallRuns->runs     = [1 => ['phase' => 'finalising', 'step' => $step, 'state' => $state, 'heartbeat' => $heartbeat ?? $old]];
    $stallRuns->failed   = [];
    $stallRuns->finished = [];
    $stallRuns->created  = [];
    $stallRuns->queued   = false;
    $relocks->count      = 0;
    $body->params        = ['unlockIds' => '[]'];
    \craft\helpers\Queue::$pushed = [];
};
$midway = ['unsorted' => ['imported' => 4, 'after' => 40] + UnsortedFiles::start()];
$cp     = new CpController();

$stall('unsorted', $midway);
$response = $cp->actionRunSync()->data;
check('stalled: the Sync button finishes the run and starts the new one, no fail, no relock', [true, [], 0, 'done', 1], [$response['success'], $stallRuns->failed, $relocks->count, $stallRuns->runs[1]['phase'], count($stallRuns->created)]);
check('stalled: the report keeps the count and says the files stopped', ['warnings', 'Unsorted files: 4 imported', UnsortedFiles::STOPPED_WARNING], [$stallRuns->finished[1][0] ?? null, $stallRuns->finished[1][1]['unsorted']['line'] ?? null, $stallRuns->finished[1][1]['unsorted']['warning'] ?? null]);

$stall('unsorted', $midway);
$status = $cp->actionSyncStatus()->data;
check('stalled: the status poll finishes it too and reads as done', ['done', 'warnings', [], 0], [$status['phase'], $status['status'], $stallRuns->failed, $relocks->count]);

$stall('unsorted', $midway);
$console = new SyncController();
$console->actionRun();
check('stalled: sync/run finishes it before starting, so the new run is not refused', ['done', [], 1], [$stallRuns->runs[1]['phase'], $stallRuns->failed, count($stallRuns->created)]);

$stall('report', ['unsorted' => ['done' => true, 'here' => 2] + UnsortedFiles::start()]);
$cp->actionRunSync();
check('stalled: dead between the Unsorted files and the report is finished too', ['done', [], 'Unsorted files: 2 already here'], [$stallRuns->runs[1]['phase'], $stallRuns->failed, $stallRuns->finished[1][1]['unsorted']['line'] ?? null]);

$stall('lock');
$cp->actionRunSync();
check('control: a run stalled anywhere else is still failed and relocked', [[1], 1], [$stallRuns->failed, $relocks->count]);

$stall('unsorted', $midway, $fresh);
$response = $cp->actionRunSync()->data;
check('control: a run that is not stale is left alone', [false, 'finalising', []], [$response['success'], $stallRuns->runs[1]['phase'], $stallRuns->failed]);

$stall('unsorted', $midway);
$stallRuns->queued = true;
$console->actionRun();
check('control: a run with a job still queued is left alone', 'finalising', $stallRuns->runs[1]['phase']);

$stall('unsorted', $midway, $fresh);
$console->actionRun();
check('control: sync/run leaves a run that is not stale alone', 'finalising', $stallRuns->runs[1]['phase']);

// The job's lock, asked for without waiting.
$untouched = fn () => [$stallRuns->runs[1]['phase'], $stallRuns->failed, $stallRuns->finished, $relocks->count];
$asIs      = ['finalising', [], [], 0];

$stall('unsorted', $midway);
$stallLock->free = false;
$response = $cp->actionRunSync()->data;
check('lock held: the Sync button says a sync is in progress and touches nothing', [false, 'A sync is already in progress — wait for it to finish.', $asIs, 0], [$response['success'], $response['error'] ?? null, $untouched(), count($stallRuns->created)]);
check('lock held: asked for the job\'s own lock, without waiting', [['acquire', 'contentiq-unsorted-1', 0]], $stallLock->log);

$stall('unsorted', $midway);
$stallLock->free = false;
$status = $cp->actionSyncStatus()->data;
check('lock held: the status poll reads as running and fails nothing', ['pending', false, $asIs], [$status['status'], $status['stale'], $untouched()]);

$stall('unsorted', $midway);
$stallLock->free = false;
$console->actionRun();
check('lock held: sync/run leaves the run alone', $asIs, $untouched());

$stall('unsorted', $midway);
UnsortedFilesJob::closeStalled($stallRuns->loadRun(1));
check('lock: released after the run is closed', ['release', 'contentiq-unsorted-1'], end($stallLock->log));

$stall('unsorted', $midway);
$late = $stallRuns->loadRun(1);
UnsortedFilesJob::closeStalled($stallRuns->loadRun(1));
$stallRuns->finished = []; // A second finish writes the same thing, so only an empty log shows it.
check('closed meanwhile: a caller that loaded the run earlier leaves it closed', [UnsortedFilesJob::STALL_CLOSED, 'done', [], []], [UnsortedFilesJob::closeStalled($late), $stallRuns->runs[1]['phase'], $stallRuns->finished, $stallRuns->failed]);
check('closed meanwhile: the lock is still let go', ['release', 'contentiq-unsorted-1'], end($stallLock->log));

// Both checks, in both places, for a run that could be closed and one that would be failed.
foreach (['unsorted', 'lock'] as $step) {
    foreach (['not stale' => [$fresh, false], 'a job still queued' => [$old, true]] as $case => [$beat, $queued]) {
        $stall($step, $midway, $beat);
        $stallRuns->queued = $queued;
        $status = $cp->actionSyncStatus()->data;
        check("status poll at {$step}, {$case}: nothing closed or failed", ['pending', $asIs], [$status['status'], $untouched()]);

        $stall($step, $midway, $beat);
        $stallRuns->queued = $queued;
        $response = $cp->actionRunSync()->data;
        check("Sync button at {$step}, {$case}: refused, nothing closed or failed", [false, $asIs], [$response['success'], $untouched()]);
    }
}

$stall('lock');
$status = $cp->actionSyncStatus()->data;
check('control: the status poll still fails a run stalled elsewhere', ['errors', true, [1], 1], [$status['status'], $status['stale'], $stallRuns->failed, $relocks->count]);

$stall('unsorted', $midway);
$stallRuns->runs[1]['phase'] = 'importing';
check('closeStalled: only a run that is finalising', [UnsortedFilesJob::STALL_OTHER, ['importing', [], [], 0]], [UnsortedFilesJob::closeStalled($stallRuns->loadRun(1)), $untouched()]);

$stall('report', ['unsorted' => ['done' => false] + UnsortedFiles::start()]);
check('closeStalled: at the report step, only when Unsorted is done', [UnsortedFilesJob::STALL_OTHER, $asIs], [UnsortedFilesJob::closeStalled($stallRuns->loadRun(1)), $untouched()]);

$stall('report');
check('closeStalled: a report step with no Unsorted files is not its business', [UnsortedFilesJob::STALL_OTHER, $asIs], [UnsortedFilesJob::closeStalled($stallRuns->loadRun(1)), $untouched()]);

\craft\web\Controller::$required = [];
\craft\web\Controller::$deny     = true;
$stall('unsorted', $midway);
$refused = null;

try {
    $cp->actionSyncStatus();
} catch (\RuntimeException $e) {
    $refused = $e->getMessage();
}

check('status poll: needs the sync permission, before it touches anything', ['forbidden: contentiq-importer:sync', $asIs], [$refused, $untouched()]);
\craft\web\Controller::$deny = false;

echo "\nConsent — Unsorted only when asked\n";

$asked = function (array $params) use ($stall, $stallRuns, $body, $cp): bool {
    $stall(null);
    $stallRuns->runs = [];
    $body->params    = $params;
    $cp->actionRunSync();

    return $stallRuns->created[0]['unsorted'];
};
check('consent: the Sync screen is off unless the box is sent ticked', [false, false, true], [$asked([]), $asked(['unsorted' => '0']), $asked(['unsorted' => '1'])]);

$consoleRun = function (bool $flag) use ($stall, $stallRuns): bool {
    $stall(null);
    $stallRuns->runs = [];
    $controller = new SyncController();

    if ($flag) {
        $controller->unsorted = true;
    }

    $controller->actionRun();

    return $stallRuns->created[0]['unsorted'];
};
check('consent: --unsorted reaches the run, and is off without it', [false, true], [$consoleRun(false), $consoleRun(true)]);
check('consent: the console offers --unsorted on run', true, in_array('unsorted', (new SyncController())->options('run'), true));

echo "\nUnsorted files — whatever a list item holds\n";

// Craft turns warnings ("Array to string conversion") into exceptions.
set_error_handler(function (int $level, string $message, string $file, int $line): never {
    throw new ErrorException($message, 0, $level, $file, $line);
});

try {
    $odd = [
        ['id' => 1, 'filename' => ['x'], 'key' => ['y']],
        ['id' => 2, 'filename' => new stdClass(), 'key' => '1/_library/two.jpg'],
        ['id' => 3, 'filename' => 'three.jpg'],
    ];
    $oddRun = UnsortedFiles::runItems(
        UnsortedFiles::start(),
        $odd,
        fn (array $i) => ['outcome' => 'failed', 'reason' => 'No.'],
        fn (array $p) => null,
        fn () => false,
    );
    check('items: a name that is not text never stops the files after it', ['file 1: No.', 'two.jpg: No.', 'three.jpg: No.'], $oddRun['progress']['failures']);

    $fakeImages->calls  = [];
    $fakeImages->result = ['id' => 1, 'reused' => false, 'warning' => null];
    $previous = [\matrixcreate\contentiqimporter\ContentIQImporter::$plugin, \Craft::$app];
    \matrixcreate\contentiqimporter\ContentIQImporter::$plugin = (object)['images' => $fakeImages];
    \Craft::$app = new class {
        public function getConfig(): object
        {
            return new class {
                public function getConfigFromFile(string $name): array { return []; }
            };
        }
    };
    $imports = new \matrixcreate\contentiqimporter\services\ImportService();
    $good    = ['key' => '1/_library/a.jpg', 'url' => 'u', 'mime' => 'image/jpeg'];
    check('items: a key or url that is not text is refused', ['failed', 'failed'], [
        $imports->importUnsortedFile(['key' => ['k']] + $good)['outcome'],
        $imports->importUnsortedFile(['url' => ['u']] + $good)['outcome'],
    ]);
    $imports->importUnsortedFile(['folder' => ['f'], 'alt' => ['a'], 'filename' => ['n']] + $good);
    check('items: an optional field that is not text is treated as not sent', ['images', 'images', 'contentiq/unsorted'], $fakeImages->calls[0] ?? null);
    $imports->importUnsortedFile(['mime' => ['image/jpeg']] + $good);
    check('items: ...mime too', 'documents', $fakeImages->calls[2][0] ?? null);
    [\matrixcreate\contentiqimporter\ContentIQImporter::$plugin, \Craft::$app] = $previous;
} catch (Throwable $e) {
    check('items: nothing in a list item throws', null, $e->getMessage());
} finally {
    restore_error_handler();
}

echo "\nRe-key — the sidebar asks once, briefly\n";

$sidebarApi = new class {
    public array $calls = [];
    public function fetchMovedAssets(int $timeout = 15, int $connectTimeout = 5): array
    {
        $this->calls[] = [$timeout, $connectTimeout];

        return ['configured' => true, 'success' => false, 'status' => 429, 'data' => null, 'error' => null, 'retryAfter' => 10];
    }
};
\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = (object)['api' => $sidebarApi];
$waits = [];
check('rekey sidebar: one short request, no wait, no retry, the warning', [AssetRekeyService::WARNING, [[5, 3]], []], [$rekeyService->run(interactive: true), $sidebarApi->calls, $waits]);
$sidebarApi->calls = [];
$rekeyService->run();
check('rekey queue and console: still the one retry, on the longer timeout', [[[15, 5], [15, 5]], [10]], [$sidebarApi->calls, $waits]);
check('rekey sidebar: the widget sync asks this way', true, str_contains($cpSrc = file_get_contents(__DIR__ . '/../src/controllers/CpController.php'), 'assetRekey->run(interactive: true)'));

// The hint's wording is client-side: these pin its branches and listeners.
echo "\nSync screen — the hint with no entry ticked\n";

$hint = substr($syncTwig, strpos($syncTwig, 'function emptySelectionHint()'), 900);
check('hint: each thing still ticked is named', true,
    str_contains($hint, "if (globals && globals.checked && unsorted && unsorted.checked) {\n                return 'No entries selected — only globals and Unsorted files will be synced.';")
    && str_contains($hint, "if (globals && globals.checked) {\n                return 'No entries selected — only globals will be synced.';")
    && str_contains($hint, "if (unsorted && unsorted.checked) {\n                return 'No entries selected — only Unsorted files will be imported.';")
    && str_contains($hint, "return 'No entries selected — nothing will be synced.';"));
check('hint: it is used, and follows both boxes', true,
    str_contains($syncTwig, 'btnHintEl.textContent = emptySelectionHint();')
    && str_contains($syncTwig, "['contentiq-globals-cb', 'contentiq-unsorted-cb'].forEach(")
    && str_contains($syncTwig, "box.addEventListener('change', updateSummary)"));

echo "\nUnsorted job — phase and lock\n";

$lock = new class {
    public bool $free = true;
    public array $log = [];
    public function acquire($name, $timeout = 0): bool { $this->log[] = ['acquire', $name, $timeout]; return $this->free; }
    public function release($name): void { $this->log[] = ['release', $name]; }
};
$guardRuns = new class extends \matrixcreate\contentiqimporter\services\SyncRunService {
    public string $phase = 'finalising';
    public ?object $lock = null;
    public function loadRun(int $id): SyncRun
    {
        $this->lock->log[] = ['load'];

        return new SyncRun($id, 'api', $this->phase, 'unsorted', 'pending', ['unsorted' => true], [], null, null, null, null, 0, 0, null, null);
    }
    public function touch(int $id): void {}
    public function getState(int $id): array { return []; }
    public function setState(int $id, array $state): void {}
    public function advance(int $id, string $phase, ?string $step = null): void {}
    public function setQueueJobId(int $id, ?int $jobId): void {}
};
$guardRuns->lock = $lock;
$guardApi = new class {
    public int $calls = 0;
    public function fetchUnfiledAssets(int $after): array
    {
        $this->calls++;

        return ['configured' => true, 'success' => true, 'status' => 200, 'data' => ['assets' => [], 'next' => null], 'error' => null, 'retryAfter' => null];
    }
};
$guardImages = new class {
    public function forgetLockedGalleries(): void {}
};
\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = (object)['syncRuns' => $guardRuns, 'api' => $guardApi, 'images' => $guardImages];
\Craft::$app = new class($lock) {
    public object $config;
    public function __construct(private object $lock)
    {
        $this->config = new class {
            public function getConfigFromFile(string $name): array { return []; }
        };
    }
    public function getMutex(): object { return $this->lock; }
};
$guard = function (string $phase, bool $free) use ($guardRuns, $guardApi, $lock): void {
    $guardRuns->phase = $phase;
    $lock->free       = $free;
    $lock->log        = [];
    $guardApi->calls  = 0;
    \craft\helpers\Queue::$pushed = [];
    (new UnsortedFilesJob(['runId' => 7]))->execute(null);
};
foreach (['done', 'failed', 'importing'] as $phase) {
    $guard($phase, true);
    check("job: does nothing for a run in the {$phase} phase", [0, 0], [$guardApi->calls, count(\craft\helpers\Queue::$pushed)]);
}
$guard('finalising', false);
check('job: does nothing while another execution holds the lock', [0, 0], [$guardApi->calls, count(\craft\helpers\Queue::$pushed)]);
$guard('finalising', true);
check('job: waits for the lock, reads the run under it, and releases it', [['acquire', 'load', 'release'], true, 1], [array_column($lock->log, 0), $lock->log[0][2] > 0, $guardApi->calls]);

echo "\nUnsorted files — a new asset and its key are saved together\n";

$txDb = new class {
    public array $log = [];
    public bool $insertFails = false;
    private array $_assets = [];
    public function beginTransaction(): object
    {
        $this->log[]   = 'begin';
        $this->_assets = \craft\elements\Asset::$store;

        return new class($this) {
            private bool $_active = true;
            public function __construct(private object $db) {}
            public function getIsActive(): bool { return $this->_active; }
            public function commit(): void { $this->_active = false; $this->db->log[] = 'commit'; }
            public function rollBack(): void { $this->_active = false; $this->db->log[] = 'rollback'; $this->db->restore(); }
        };
    }
    public function restore(): void { \craft\elements\Asset::$store = $this->_assets; }
    public function columnExists(string $table, string $column): bool { return true; }
    public function createCommand(): object
    {
        return new class($this) {
            private array $_row = [];
            public function __construct(private object $db) {}
            public function insert(string $table, array $row): static { $this->_row = [$table, $row]; return $this; }
            public function update(string $table, array $values, array $where): static { $this->_row = []; return $this; }
            public function execute(): int
            {
                if ($this->_row === []) {
                    return 1;
                }
                if ($this->db->insertFails) {
                    throw new RuntimeException('insert failed');
                }
                $this->db->log[] = 'key';
                \craft\db\Query::$tables[$this->_row[0]][] = $this->_row[1];

                return 1;
            }
        };
    }
};
\Craft::$guzzle = new class {
    public function request(string $method, string $url, array $options): object
    {
        file_put_contents($options['sink'], 'bytes');

        return new class { public function getStatusCode(): int { return 200; } };
    }
};
\Craft::$app = new class($txDb) {
    public function __construct(private object $db) {}
    public function getDb(): object { return $this->db; }
    public function getConfig(): object { return new class { public function getGeneral(): object { return (object)['devMode' => true]; } }; }
    public function getPath(): object { return new class { public function getTempPath(): string { return sys_get_temp_dir(); } }; }
    public function getElements(): object
    {
        return new class($this->db) {
            public function __construct(private object $db) {}
            public function saveElement($asset): bool
            {
                $this->db->log[] = 'asset';
                $asset->id = 970;
                \craft\elements\Asset::$store[970] = $asset;

                return true;
            }
        };
    }
};
$txImages = new ImageImportService();
$setPrivate($txImages, ['_volume' => new \craft\models\Volume(1), '_folder' => $unsortedFolder, '_lockedGalleries' => [], '_allowPrivateAssetUrls' => true, '_privateUrlBypassLogged' => true]);
$download = function (bool $insertFails) use ($txDb, $txImages, $file): ?array {
    $txDb->log         = [];
    $txDb->insertFails = $insertFails;
    \craft\elements\Asset::$store = [];
    \craft\db\Query::$tables['{{%contentiq_asset_syncs}}'] = [];

    return $txImages->importUnfiled($file('1/_library/new.jpg'), true);
};
$result = $download(false);
check('transaction: the asset and its key are written inside one', [970, ['begin', 'asset', 'key', 'commit']], [$result['id'] ?? null, array_slice($txDb->log, 0, 4)]);
$result = $download(true);
check('transaction: a key that cannot be written takes the new asset back with it', [null, ['begin', 'asset', 'rollback'], []], [$result, $txDb->log, \craft\elements\Asset::$store]);
check('transaction: the reason is the save, not the download', 'Craft couldn’t save it.', $txImages->getLastError());

// -----------------------------------------------------------------------------
// Replaced files (GET assets/fingerprints, 1.48.0): the real re-key, the real
// set-aside and the real import, against a fake ContentiQ. The fake save
// REWRITES the temp file, as Craft does to a picture.
// -----------------------------------------------------------------------------
require_once __DIR__ . '/../src/helpers/AssetFingerprint.php';

use matrixcreate\contentiqimporter\helpers\AssetFingerprint;

echo "\nReplaced files — a sync end to end\n";

$prevZone = date_default_timezone_get();
// Craft's date columns are UTC with no zone: read in any other they are wrong.
date_default_timezone_set('Australia/Sydney');

$syncs = '{{%contentiq_asset_syncs}}';

/** What ContentiQ holds: key => [bytes, bytes_since, key_since]; and its moved list. */
$ciq = new class {
    public array $files = [];
    public array $moved = [];
    public bool $complete = true;
    public ?array $answer = null;
    public array $calls = [];

    public function fetchMovedAssets(int $timeout = 15, int $connectTimeout = 5): array
    {
        return $this->_ok(['moved' => $this->moved]);
    }

    public function fetchAssetFingerprints(int $timeout = 15, int $connectTimeout = 5): array
    {
        $this->calls[] = [$timeout, $connectTimeout];

        if ($this->answer !== null) {
            return $this->answer;
        }

        $list = [];

        foreach ($this->files as $key => [$bytes, $bytesSince, $keySince]) {
            $list[$key] = ['sha256' => hash('sha256', $bytes), 'bytes_since' => $bytesSince, 'key_since' => $keySince];
        }

        return $this->_ok(['schema_version' => '1.12.0', 'complete' => $this->complete, 'fingerprints' => $list]);
    }

    private function _ok(array $data): array
    {
        return ['configured' => true, 'success' => true, 'status' => 200, 'data' => $data, 'error' => null, 'retryAfter' => null];
    }
};

$fpDb = new class {
    public array $missing = [];
    public ?int $refuseRow = null;
    public array $writes = [];
    public array $inserts = [];
    public array $tables = [];
    public int $nextRow = 1;

    public function columnExists(string $table, string $column): bool
    {
        return !in_array($column, $this->missing, true);
    }

    public function beginTransaction(): object
    {
        // A rollback puts the tables back, as a database would.
        return new class(\craft\db\Query::$tables) {
            private bool $_open = true;
            public function __construct(private array $_before) {}
            public function commit(): void { $this->_open = false; }
            public function rollBack(): void { $this->_open = false; \craft\db\Query::$tables = $this->_before; }
            public function getIsActive(): bool { return $this->_open; }
        };
    }

    public function createCommand(): object
    {
        return new class($this) {
            private array $_do = [];

            public function __construct(private object $db) {}

            public function insert(string $table, array $values): static { $this->_do = ['insert', $table, $values, []]; return $this; }
            public function update(string $table, array $values, array $where): static { $this->_do = ['update', $table, $values, $where]; return $this; }
            public function delete(string $table, array $where): static { $this->_do = ['delete', $table, [], $where]; return $this; }

            public function execute(): int
            {
                [$verb, $table, $values, $where] = $this->_do;

                if (array_intersect(array_keys($values), $this->db->missing) !== []) {
                    throw new RuntimeException('Unknown column');
                }

                $column = array_key_first($where);

                if ($verb === 'insert') {
                    \craft\db\Query::$tables[$table][] = ['id' => $this->db->nextRow++] + $values;
                    $this->db->inserts[] = $values;
                } elseif ($verb === 'delete') {
                    \craft\db\Query::$tables[$table] = array_values(array_filter(\craft\db\Query::$tables[$table], fn ($row) => $row[$column] != $where[$column]));
                } else {
                    if ($column === 'id' && $where['id'] === $this->db->refuseRow) {
                        throw new RuntimeException('write refused');
                    }

                    foreach (\craft\db\Query::$tables[$table] as &$row) {
                        if ($row[$column] == $where[$column]) {
                            $row = array_merge($row, $values);
                        }
                    }
                }

                $this->db->writes[] = $verb;
                $this->db->tables[$table] = true;

                return 1;
            }
        };
    }
};

$fpSite = new class {
    /** UTC, as Craft stores it: when the next asset is saved. */
    public string $now = '2026-12-10 12:00:00';
    public int $nextAsset = 500;
    public int $saved = 0;
    public bool $downloadFails = false;
    public bool $moveFails = false;
    public int $moveThrows = 0;

    public function element(int $id, string $filename, ?string $created = null, int $folderId = 10): void
    {
        $created ??= $this->now;
        \craft\elements\Asset::make($id, $filename, $folderId, str_replace(' ', 'T', $created) . '+00:00');
        \craft\db\Query::$tables['{{%elements}}'][] = ['id' => $id, 'dateCreated' => $created, 'dateDeleted' => null];
        \craft\db\Query::$tables['{{%assets}}'][] = ['id' => $id, 'folderId' => $folderId];
    }
};

// Folders by id: the page's, its gallery, its flat legacy base; Replaced is made on demand.
$fpFolders = new class($fpSite) {
    public array $paths = [];

    public function __construct(private object $site) {}

    public function getFolderById(int $id): ?\craft\models\VolumeFolder
    {
        if (!isset($this->paths[$id])) {
            return null;
        }

        $folder       = new \craft\models\VolumeFolder($id, 1);
        $folder->path = $this->paths[$id] . '/';

        return $folder;
    }

    public function ensureFolderByFullPathAndVolume(string $path, $volume, bool $justRecord = true): \craft\models\VolumeFolder
    {
        $id = array_search($path, $this->paths, true);

        if ($id === false) {
            $id = max(array_keys($this->paths)) + 1;
            $this->paths[$id] = $path;
        }

        return $this->getFolderById($id);
    }

    public function findFolder(array $criteria): ?\craft\models\VolumeFolder
    {
        $id = array_search(rtrim($criteria['path'], '/'), $this->paths, true);

        return $id === false ? null : $this->getFolderById($id);
    }

    public function moveAsset($asset, $folder): bool
    {
        if ($this->site->moveFails) {
            return false;
        }

        if ($asset->id === $this->site->moveThrows) {
            throw new RuntimeException('disk');
        }

        $taken = fn (string $name) => array_filter(\craft\elements\Asset::$store, fn ($a) => $a->folderId === $folder->id && $a->filename === $name);
        $name  = $asset->filename;

        for ($i = 1; $taken($name) !== []; $i++) {
            if (!$asset->avoidFilenameConflicts) {
                return false;
            }

            $name = "{$asset->filename}_{$i}";
        }

        $asset->filename = $name;
        $asset->folderId = $folder->id;

        foreach (\craft\db\Query::$tables['{{%assets}}'] as &$row) {
            if ($row['id'] === $asset->id) {
                $row['folderId'] = $folder->id;
            }
        }

        return true;
    }
};

\Craft::$guzzle = new class($ciq, $fpSite) {
    public function __construct(private object $ciq, private object $site) {}

    public function request(string $method, string $url, array $options): object
    {
        $key = substr(parse_url($url, PHP_URL_PATH), 1);
        $ok  = !$this->site->downloadFails && isset($this->ciq->files[$key]);
        file_put_contents($options['sink'], $ok ? $this->ciq->files[$key][0] : 'no');

        return new class($ok) {
            public function __construct(private bool $ok) {}
            public function getStatusCode(): int { return $this->ok ? 200 : 404; }
        };
    }
};
\Craft::$app = new class($fpDb, $fpSite, $fpFolders) {
    public function __construct(private object $db, private object $site, private object $folders) {}
    public function getDb(): object { return $this->db; }
    public function getAssets(): object { return $this->folders; }
    public function getVolumes(): object
    {
        return new class {
            public function getVolumeByHandle(string $handle): \craft\models\Volume { return new \craft\models\Volume(1); }
        };
    }
    public function getConfig(): object
    {
        return new class {
            public function getGeneral(): object { return (object)['devMode' => true]; }
            public function getConfigFromFile(string $name): array { return ['assetFolderStrategy' => 'sitemap', 'allowPrivateAssetUrls' => true]; }
        };
    }
    public function getPath(): object { return new class { public function getTempPath(): string { return sys_get_temp_dir(); } }; }
    public function getElements(): object
    {
        return new class($this->site) {
            public function __construct(private object $site) {}
            public function saveElement($asset): bool
            {
                file_put_contents($asset->tempFilePath, 're-encoded by Craft');
                $asset->id = $this->site->nextAsset++;
                $this->site->saved++;
                [$folder, $filename] = explode('}', $asset->newLocation);
                $this->site->element($asset->id, $filename, null, (int)substr($folder, strlen('{folder:')));

                return true;
            }
        };
    }
};
$fpService = new AssetRekeyService();
\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = (object)['api' => $ciq, 'assetRekey' => $fpService];
$fpImages  = new ImageImportService();
$setPrivate($fpImages, ['_volume' => new \craft\models\Volume(1), '_folder' => $pageFolder, '_relocate' => false, '_legacyFolderPath' => null, '_allowPrivateAssetUrls' => true, '_privateUrlBypassLogged' => true]);

$reset = function () use ($ciq, $fpDb, $fpSite, $fpFolders, $fpService, $fpImages, $syncs): void {
    $fpService->forgetFingerprints();
    $fpImages->forgetLockedGalleries();
    [\craft\elements\Entry::$blocks, \craft\elements\Entry::$blockReads, \craft\elements\Entry::$blockReadFails] = [[], 0, false];
    \craft\db\Query::$tables['{{%volumefolders}}'] = [];
    \craft\db\Query::$tables['{{%contentiq_entry_syncs}}'] = [];
    $fpFolders->paths = [10 => 'contentiq/page', 30 => 'contentiq', 40 => 'contentiq/page/gallery'];
    $fpSite->moveFails = false;
    $fpDb->inserts = [];
    $fpDb->tables = [];
    \craft\db\Query::$tables['{{%assets}}'] = [];
    \craft\db\Query::$tables[$syncs] = [];
    \craft\db\Query::$tables['{{%elements}}'] = [];
    \craft\elements\Asset::$store = [];
    [$ciq->files, $ciq->moved, $ciq->complete, $ciq->answer, $ciq->calls] = [[], [], true, null, []];
    [$fpDb->missing, $fpDb->refuseRow, $fpDb->writes, $fpDb->nextRow] = [[], null, [], 1];
    [$fpSite->now, $fpSite->nextAsset, $fpSite->saved, $fpSite->downloadFails] = ['2026-12-10 12:00:00', 500, 0, false];
};
$before = '2026-12-01T00:00:00+00:00';
$after  = '2026-12-20T00:00:00+00:00';
$put    = function (string $key, string $bytes, ?string $bytesSince = null, ?string $keySince = null) use ($ciq, $before): void {
    $ciq->files[$key] = [$bytes, $bytesSince ?? $before, $keySince ?? $before];
};
$pageImage = fn (string $key) => $fpImages->importFromField(['key' => $key, 'url' => 'http://127.0.0.1/' . $key, 'filename' => basename($key)])['id'] ?? null;
// One sync of one page: the re-key, the set-aside, then the page's picture.
$sync = function (?string $key = null) use ($fpService, $pageImage): array {
    $fpService->run();
    $warning = $fpService->setAsideReplaced();

    return [$key === null ? null : $pageImage($key), $warning];
};
$keys    = fn () => array_column(\craft\db\Query::$tables[$syncs], 'image_key');
$records = fn () => array_column(\craft\db\Query::$tables[$syncs], 'source_sha256');
// A copy from before this release: a row with no record.
$oldCopy = function (string $key, int $id, string $created, array $note = []) use ($fpDb, $fpSite, $syncs): void {
    $fpSite->element($id, basename($key), $created);
    \craft\db\Query::$tables[$syncs][] = $note + ['id' => $fpDb->nextRow++, 'element_id' => $id, 'image_key' => $key];
};

$k = '1/340/team.jpg';

$reset();
$put($k, 'first');
$first = $sync($k)[0];
check('record: the sha256 is of the bytes downloaded, not of the file Craft saved', [hash('sha256', 'first')], $records());
$again  = $sync($k)[0];
$again2 = $sync($k)[0];
check('unchanged: a picture Craft re-encodes, synced twice more, stays one asset', [500, 500, 500, 1], [$first, $again, $again2, $fpSite->saved]);
$fpDb->writes = [];
$sync();
check('unchanged: nothing is written for a kept copy', [], $fpDb->writes);

// Case 1 (and delete + upload under the same name): new bytes at the same key.
$put($k, 'second', $after);
[$new, $warning] = $sync($k);
check('replaced: the synced page gets a new asset; the old one stays for the others', [501, true, null], [$new, isset(\craft\elements\Asset::$store[500]), $warning]);
check('replaced: the old row is set aside under its row id, the new one answers to the key', ["{$k}#replaced-1", $k], $keys());
check('replaced: and the next sync changes nothing', [501, 2], [$sync($k)[0], $fpSite->saved]);
$put($k, 'third', $after);
check('replaced twice: a second new asset, two rows set aside', [502, ["{$k}#replaced-1", "{$k}#replaced-2", $k]], [$sync($k)[0], $keys()]);

// Case 2: a file renamed, another uploaded under the old name, no sync between.
$reset();
$put($k, 'first');
$sync($k);
$a = '1/340/a.jpg';
$b = '1/340/b.jpg';
$reset();
$put($a, 'picture one');
$sync($a);
$ciq->moved = [['from' => $a, 'to' => $b, 'not_before' => $before]];
$put($a, 'picture two', $after, $after);
$put($b, 'picture one', $before, $after);
check('rename + reuse of the name: the old name gets the new picture, the renamed one keeps its copy', [501, 500, 2], [$sync($a)[0], $sync($b)[0], $fpSite->saved]);

// Replaced with a file of the same size, then moved.
$reset();
$put($a, 'AAAA');
$sync($a);
unset($ciq->files[$a]);
$ciq->moved = [['from' => $a, 'to' => $b, 'not_before' => $before]];
$put($b, 'BBBB', $after, $after);
check('replaced then moved (same size): the re-key follows it, then it is set aside', [501, ["{$b}#replaced-1", $b]], [$sync($b)[0], $keys()]);
check('set aside: the re-key note is cleared with the key', [null, null], [\craft\db\Query::$tables[$syncs][0]['rekeyed_key'] ?? null, \craft\db\Query::$tables[$syncs][0]['rekeyed_element_id'] ?? null]);

// An editor's crop (other bytes on the site) is never ContentiQ's business.
$reset();
$put($k, 'first');
$sync($k);
\craft\elements\Asset::$store[500]->alt = 'edited';
check('editor’s crop or alt, with a record: untouched', [500, [$k], 1], [$sync($k)[0], $keys(), $fpSite->saved]);

// ContentiQ reset a file's time: the date may move, the bytes did not.
$put($k, 'first', '2027-01-01T00:00:00+00:00', '2027-01-01T00:00:00+00:00');
check('a later date on the same bytes sets nothing aside', [500, 1], [$sync($k)[0], $fpSite->saved]);

echo "\nReplaced files — copies with no record\n";

$reset();
$put($k, 'first');
$oldCopy($k, 700, '2026-12-10 12:00:00');
$fpDb->writes = [];
check('no record, made after those bytes and that key: kept, and nothing written', [700, [], 0], [$sync($k)[0], $fpDb->writes, $fpSite->saved]);
check('no record: ContentiQ’s sha256 is never taken for a copy not downloaded here', [], array_filter($records()));

$reset();
$put($k, 'first', '2026-12-10T12:00:00+00:00', '2026-12-10T12:00:00+00:00');
$oldCopy($k, 700, '2026-12-10 12:00:00');
check('no record: made in the very second of the bytes is kept (UTC column, any server zone)', 700, $sync($k)[0]);

$reset();
$put($k, 'first', '2026-12-10T12:00:01+00:00');
$oldCopy($k, 700, '2026-12-10 12:00:00');
check('no record: older than the bytes by a second is set aside', [500, ["{$k}#replaced-1", $k]], [$sync($k)[0], $keys()]);

$reset();
$put($k, 'first', $before, $after);
$oldCopy($k, 700, '2026-12-10 12:00:00');
check('no record: older than the file’s hold on the key is set aside', 500, $sync($k)[0]);

$reset();
$put($a, 'first', $before, $before);
$oldCopy($a, 700, '2026-12-10 12:00:00');
unset($ciq->files[$a]);
$ciq->moved = [['from' => $a, 'to' => $b, 'not_before' => $before]];
$put($b, 'first', $before, $after);
check('no record: moved then synced is still the one copy (the re-key note stands for key_since)', [700, 700, 0, [$b]], [$sync($b)[0], $sync($b)[0], $fpSite->saved, $keys()]);
\craft\db\Query::$tables[$syncs][0]['rekeyed_key'] = $a;
check('no record: a note for another key does not count', 500, $sync($b)[0]);

$reset();
$put($b, 'first', $after, $after);
$oldCopy($b, 700, '2026-12-10 12:00:00', ['rekeyed_key' => $b, 'rekeyed_element_id' => 700]);
check('no record: the note never stands for the bytes’ date', 500, $sync($b)[0]);

foreach (['bytes_since' => ['soon', $before], 'key_since' => [$before, '2026-12-01T00:00:00']] as $field => [$bytesSince, $keySince]) {
    $reset();
    $put($k, 'first', $bytesSince, $keySince);
    $oldCopy($k, 700, '2026-12-10 12:00:00');
    check("no record: an unreadable {$field} keeps the copy and warns", [700, AssetRekeyService::REPLACED_WARNING, [$k]], [...$sync($k), $keys()]);
}
$reset();
$put($k, 'first', $after);
$oldCopy($k, 700, '2026-01-01 00:00:00');
\craft\db\Query::$tables['{{%elements}}'][0]['dateCreated'] = '';
check('no record: an element date that cannot be read keeps the copy and warns', [AssetRekeyService::REPLACED_WARNING, [$k]], [$sync()[1], $keys()]);
$reset();
$put($k, 'first');
$sync($k);
$ciq->answer = ['configured' => true, 'success' => true, 'status' => 200, 'error' => null, 'retryAfter' => null, 'data' => ['complete' => true, 'fingerprints' => [$k => ['sha256' => hash('sha256', 'second')]]]];
check('with a record the dates are not needed', ["{$k}#replaced-1"], [$sync()[1], $keys()][1]);

// Adopted by name (Step B): no record, and an earlier record is cleared.
$reset();
$put($k, 'first');
$fpSite->element(700, 'team-jpg');
check('adoption by name writes no record', [700, [null]], [$sync($k)[0], $records()]);
$upsert->invoke($fpImages, $k, 700, 'abc');
$upsert->invoke($fpImages, $k, 700);
check('upsert: a change without a download clears the record', [null], $records());

echo "\nReplaced files — what is left alone, and failures\n";

$reset();
$put($k, 'first');
$sync($k);
$put($k, 'second', $after);
$ciq->complete = false;
$ciq->files['1/340/other.jpg'] = ['x', $before, $before];
$oldCopy('1/340/unlisted.jpg', 700, '2026-01-01 00:00:00');
[$new, $warning] = $sync($k);
check('complete false: listed keys are still judged, unlisted left, one warning', [501, AssetRekeyService::REPLACED_WARNING, true], [$new, $warning, in_array('1/340/unlisted.jpg', $keys(), true)]);

$reset();
$oldCopy('1/340/Team.jpg', 700, '2026-01-01 00:00:00');
$put($k, 'first');
$sync();
check('a key differing only in case is another file', ['1/340/Team.jpg'], $keys());

$long = '1/340/' . str_repeat('é', 245) . '.jpg';
$reset();
$put($long, 'first', $after);
$oldCopy($long, 700, '2026-01-01 00:00:00');
$sync();
check('a 255-character key: the set-aside key still fits the column', [255, 255, true], [mb_strlen($long), mb_strlen($keys()[0]), str_ends_with($keys()[0], '#replaced-1')]);
$reset();
$put($long . 'x', 'first', $after);
$oldCopy($long, 700, '2026-01-01 00:00:00');
$sync();
check('a 256-character key in the feed is no stored key', [$long], $keys());

$reset();
$put($k, 'first');
$sync($k);
$put($k, 'second', $after);
$fpSite->downloadFails = true;
check('a failed download afterwards gives no picture, never the old one', [null, null, ["{$k}#replaced-1"]], [$sync($k)[0], $sync($k)[0], $keys()]);
$fpSite->downloadFails = false;
check('and the next good sync brings the new one', 501, $sync($k)[0]);

$reset();
$put($k, 'first', $after);
$put($a, 'first', $after);
$oldCopy($k, 700, '2026-01-01 00:00:00');
$oldCopy($a, 701, '2026-01-01 00:00:00');
$fpDb->refuseRow = 1;
check('one refused write: the one warning, and the rest carry on', [AssetRekeyService::REPLACED_WARNING, [$k, "{$a}#replaced-2"]], [$sync()[1], $keys()]);

$reset();
$put($k, 'first', $after);
$oldCopy($k, 700, '2026-01-01 00:00:00');
$fpDb->writes = [];
check('dry run: nothing asked, nothing written', [null, [], [], [$k]], [$fpService->setAsideReplaced(true), $ciq->calls, $fpDb->writes, $keys()]);
$fail = fn (int $status, bool $configured = true) => ['configured' => $configured, 'success' => false, 'status' => $status, 'data' => null, 'error' => null, 'retryAfter' => null];
$fpService->wait = fn (int $seconds) => null;
$ciq->answer = $fail(404);
check('older ContentiQ (404): silent', null, $fpService->setAsideReplaced());
$ciq->answer = $fail(0, false);
check('API not configured: silent', null, $fpService->setAsideReplaced());
$ciq->answer = $fail(500);
$ciq->calls  = [];
check('a failed request: asked twice, one warning, nothing changed', [AssetRekeyService::REPLACED_WARNING, 2, [$k]], [$fpService->setAsideReplaced(), count($ciq->calls), $keys()]);
$ciq->calls = [];
check('the sidebar asks once, briefly', [AssetRekeyService::REPLACED_WARNING, [[5, 3]]], [$fpService->setAsideReplaced(interactive: true), $ciq->calls]);
$ciq->answer = ['success' => true, 'status' => 200, 'data' => ['fingerprints' => []]] + $fail(200);
check('an answer with no complete flag is a warning', AssetRekeyService::REPLACED_WARNING, $fpService->setAsideReplaced());
$ciq->answer = ['success' => true, 'status' => 200, 'data' => ['complete' => true, 'fingerprints' => [$k => ['sha256' => 'no']]]] + $fail(200);
check('an entry with no real sha256 changes nothing, and warns', [AssetRekeyService::REPLACED_WARNING, [$k]], [$fpService->setAsideReplaced(), $keys()]);
$ciq->answer = ['success' => true, 'status' => 200, 'data' => ['complete' => true, 'fingerprints' => []]] + $fail(200);
check('an empty, complete list is silent', null, $fpService->setAsideReplaced());
check('replaced warning: the words', 'Couldn’t check ContentiQ for all replaced files, so some may still be the old version. Sync again in a few minutes.', AssetRekeyService::REPLACED_WARNING);

// Code updated, `craft up` not yet run: no record column.
$reset();
$fpDb->missing = ['source_sha256', 'rekeyed_key', 'rekeyed_element_id'];
$put($k, 'first');
$first = $sync($k)[0];
check('no new columns yet: imports, then keeps by date, names no column', [500, [500, null]], [$first, $sync($k)]);
$put($k, 'second', $after);
$fpSite->now = '2026-12-21 00:00:00';
check('no new columns yet: a replaced file is still noticed by date', 501, $sync($k)[0]);

echo "\nReplaced files — Unsorted, and elements two rows share\n";

$u = '1/_library/logo.png';
$reset();
$put($u, 'first');
$fpImages->importUnfiled(['key' => $u, 'url' => 'http://127.0.0.1/' . $u, 'filename' => 'logo.png'], true);
check('unsorted: its download is recorded too (and the second write keeps it)', [hash('sha256', 'first')], $records());
$put($u, 'second', $after);
$sync();
$res = $fpImages->importUnfiled(['key' => $u, 'url' => 'http://127.0.0.1/' . $u, 'filename' => 'logo.png'], true);
check('unsorted: the row written with the asset, in its transaction, already has the record', hash('sha256', 'second'), $fpDb->inserts[1]['source_sha256'] ?? null);
check('unsorted: after a set-aside the new file is imported as new, with no extra keys in the result', [501, false, false], [$res['id'], $res['reused'], array_key_exists('sha256', $res)]);

// The old filename-collapse bug: one element, two keys. The older owns it.
$shared = function (string $replaced) use ($reset, $put, $oldCopy, $fpDb, $syncs, $a, $b, $before, $after): void {
    $reset();
    $put($a, 'one', $replaced === $a ? $after : $before);
    $put($b, 'two', $replaced === $b ? $after : $before);
    $oldCopy($a, 700, '2026-12-10 12:00:00');
    \craft\db\Query::$tables[$syncs][] = ['id' => $fpDb->nextRow++, 'element_id' => 700, 'image_key' => $b];
};
$shared($a);
check('shared element, owner replaced: the other key still re-imports as its own', [500, ["{$a}#replaced-1", $b]], [$sync($b)[0], $keys()]);
$shared($b);
check('shared element, other key replaced: the owner keeps it', [700, 500, [$a, "{$b}#replaced-2", $b]], [$sync($a)[0], $sync($b)[0], $keys()]);

echo "\nReplaced files — migration and wiring\n";

require_once __DIR__ . '/../src/migrations/m261225_000002_add_source_sha256_to_asset_syncs.php';
$migration2 = new \matrixcreate\contentiqimporter\migrations\m261225_000002_add_source_sha256_to_asset_syncs();
$migration2->db = new class {
    public array $columns = [];
    public function columnExists($table, $column): bool { return in_array($column, $this->columns, true); }
};
$migration2->safeUp();
$migration2->safeUp();
check('migration: adds the record column, once', ['source_sha256'], $migration2->added);
check('migration: a fresh install has it too', true, str_contains(file_get_contents(__DIR__ . '/../src/migrations/Install.php'), "'source_sha256'      => \$this->string(64)->null()"));
$inOrder = function (string $file, array $needles): bool {
    $source = file_get_contents(__DIR__ . '/../src/' . $file);
    $at     = -1;

    foreach ($needles as $needle) {
        $next = strpos($source, $needle, $at + 1);

        if ($next === false) {
            return false;
        }

        $at = $next;
    }

    return true;
};
check('wiring: StageRunJob, after the re-key and before pages and globals are planned', true, $inOrder('jobs/StageRunJob.php', ['assetRekey->run(', "assetRekey->setAsideReplaced((bool)(\$run->options['dryRun']", 'planner->plan(', "'replacedWarning' => \$replacedWarning", 'new ImportPagesJob']));
check('wiring: the console import', true, $inOrder('console/controllers/ImportController.php', ['assetRekey->run($this->dryRun)', 'assetRekey->setAsideReplaced($this->dryRun)', '_runBatch(']));
check('wiring: the sidebar sync', true, $inOrder('controllers/CpController.php', ['assetRekey->run(interactive: true)', 'assetRekey->setAsideReplaced(interactive: true)', 'imports->importPage($data, dryRun: false)', "\$result['warnings'][] = \$replacedWarning"]));
check('wiring: the report, on both screens', [true, true, true], [
    str_contains(file_get_contents(__DIR__ . '/../src/templates/_cp/sync-result.twig'), '{{ run.result.replacedWarning }}'),
    $inOrder('controllers/CpController.php', ["'replacedWarning' => \$run->state['replacedWarning']"]),
    str_contains(file_get_contents(__DIR__ . '/../src/console/controllers/SyncController.php'), "stdout(\$run->state['replacedWarning']"),
]);

echo "\nReplaced files — adoption by name\n";

$reset();
$put($k, 'new');
$fpSite->element(700, 'team-jpg', '2026-11-01 00:00:00');
$first = $sync($k)[0];
check('a same-named file older than ContentiQ’s is not adopted, and sync 2 changes nothing', [500, 500, 1, [$k]], [$first, $sync($k)[0], $fpSite->saved, $keys()]);

foreach (['bytes_since' => [$after, $before], 'key_since' => [$before, $after]] as $field => [$bytesSince, $keySince]) {
    $reset();
    $put($k, 'new', $bytesSince, $keySince);
    $fpSite->element(700, 'team-jpg');
    check("adoption: older than {$field} alone is enough to refuse", 500, $sync($k)[0]);
}

$reset();
$put($k, 'first');
$sync($k);
\craft\db\Query::$tables[$syncs] = [];
check('an importer-made asset with no row is adopted, and sync 2 changes nothing', [500, 500, 1], [$sync($k)[0], $sync($k)[0], $fpSite->saved]);

$old = function () use ($reset, $fpSite): void {
    $reset();
    $fpSite->element(700, 'team-jpg', '2026-11-01 00:00:00');
};
$old();
check('no entry for the key: adopted', [700, 0], [$sync($k)[0], $fpSite->saved]);
foreach (['404' => $fail(404), 'a failed fetch' => $fail(500), 'an API not configured' => $fail(0, false)] as $case => $answer404) {
    $old();
    $put($k, 'new', $after, $after);
    $ciq->answer = $answer404;
    check("{$case}: adopted", [700, 0], [$sync($k)[0], $fpSite->saved]);
}
$old();
$ciq->answer = ['success' => true, 'status' => 200, 'data' => ['complete' => true, 'fingerprints' => [$k => ['sha256' => hash('sha256', 'x'), 'bytes_since' => 'soon', 'key_since' => $after]]]] + $fail(200);
check('an entry with an unreadable date: adopted', 700, $sync($k)[0]);
$old();
$put($k, 'new', $after, $after);
check('no key: adopted', 700, $fpImages->importFromField(['url' => 'http://127.0.0.1/' . $k, 'filename' => 'team.jpg'])['id']);
check('a dry run: adopted, and nothing asked', [700, []], [$fpImages->importFromField(['key' => $k, 'url' => 'http://127.0.0.1/' . $k, 'filename' => 'team.jpg'], true)['id'], $ciq->calls]);

// A page job in a process that never ran the pass.
$old();
$put($k, 'new', $after, $after);
$other = '1/340/hero.jpg';
$put($other, 'hero', $after, $after);
$fpSite->element(701, 'hero-jpg', '2026-11-01 00:00:00');
check('none loaded: asked once, briefly, and judged by it', [500, 501, [[5, 3]]], [$pageImage($k), $pageImage($other), $ciq->calls]);
$old();
$fpSite->element(701, 'hero-jpg', '2026-11-01 00:00:00');
$ciq->answer = $fail(500);
check('none loaded and the request fails: adopted, not asked again', [700, 701, 1], [$pageImage($k), $pageImage($other), count($ciq->calls)]);

// The loaded list never outlives a pass, a reset or a page batch.
$old();
$sync();
$put($k, 'new', $after, $after);
$fpImages->reset();
$setPrivate($fpImages, ['_volume' => new \craft\models\Volume(1), '_folder' => $pageFolder, '_allowPrivateAssetUrls' => true, '_privateUrlBypassLogged' => true]);
check('reset() drops the loaded list', 500, $pageImage($k));
$old();
$sync();
$put($k, 'new', $after, $after);
$fpService->setAsideReplaced(true);
check('the next pass drops it too, even a dry run', 500, $pageImage($k));

// The flat base folder a sitemap site used before.
$legacy = function (string $created) use ($reset, $put, $fpSite, $setPrivate, $fpImages, $sync, $k, $after): array {
    $reset();
    $put($k, 'new', $after, $after);
    $fpSite->element(700, 'team-jpg', $created, 30);
    $setPrivate($fpImages, ['_relocate' => true, '_legacyFolderPath' => 'contentiq']);
    $first = $sync($k)[0];

    return [$first, $sync($k)[0], $fpSite->saved, \craft\elements\Asset::$store[700]->folderId];
};
check('legacy folder: an older file is not adopted, and stays put', [500, 500, 1, 30], $legacy('2026-11-01 00:00:00'));
check('legacy folder: a newer one is adopted and filed', [700, 700, 0, 10], $legacy('2026-12-21 00:00:00'));
$setPrivate($fpImages, ['_relocate' => false, '_legacyFolderPath' => null]);

check('mayAdopt: exactly both dates is enough, no date is not', [true, false], [
    AssetFingerprint::mayAdopt(new DateTime($after), ['bytes_since' => $after, 'key_since' => $after]),
    AssetFingerprint::mayAdopt(null, ['bytes_since' => $before, 'key_since' => $before]),
]);

echo "\nReplaced files — gallery folders\n";

$g = '1/340/a-long-gallery-name.jpg';
// One sync of a page whose gallery (folder 40) holds the file at $key.
$page = function (string $key, bool $gallery = true, bool $dryRun = false) use ($fpService, $fpImages): array {
    $fpService->run($dryRun);
    $fpService->setAsideReplaced($dryRun);
    $fpImages->setProtectedFolderIds([]);
    $fpImages->setGalleryFolderIds($gallery ? [40] : []);
    $fpImages->importFromField(['key' => $key, 'url' => 'http://127.0.0.1/' . $key, 'filename' => basename($key)], $dryRun, folderPathOverride: 'contentiq/page/gallery');
    $fpImages->setProtectedFolderIds($gallery ? [40] : []);

    return $fpImages->moveReplacedFromProtectedFolders($dryRun);
};
$in = fn (int $folder) => array_values(array_keys(array_filter(\craft\elements\Asset::$store, fn ($a) => $a->folderId === $folder)));
$replaced = function (string $key, int $times = 1, bool $gallery = true) use ($reset, $put, $page, $after): array {
    $reset();
    $put($key, 'v0');
    $page($key, $gallery);
    $warnings = [];

    for ($i = 1; $i <= $times; $i++) {
        $put($key, "v{$i}", $after);
        $warnings = array_merge($warnings, $page($key, $gallery));
    }

    return $warnings;
};

$warnings = $replaced($g);
check('one replacement: the gallery shows the new file only, the old one is in Replaced', [[501], [500], 'contentiq/page/gallery/Replaced', []], [$in(40), $in(41), $fpFolders->paths[41] ?? null, $warnings]);
$warnings = $replaced($g, 2);
check('two replacements: both old copies in Replaced, though they share a name', [[502], [500, 501], []], [$in(40), $in(41), $warnings]);
$page($g);
check('a later sync moves nothing back, and makes no Replaced inside Replaced', [[502], [500, 501], 4], [$in(40), $in(41), count($fpFolders->paths)]);
$replaced($g, 1, false);
check('an ordinary folder keeps the old copy where it is', [[500, 501], false], [$in(40), isset($fpFolders->paths[41])]);

$long = '1/' . str_repeat('a', 243) . '/pic.jpg';
$replaced($long);
check('a long key, shortened when set aside, is still matched', [[501], [500]], [$in(40), $in(41)]);

$replaced($g, 1, false);
$fpService->setAsideReplaced();
check('the start-of-sync pass moves nothing by itself', [500, 501], $in(40));
$fpImages->setProtectedFolderIds([40]);
check('dry run: nothing moves', [[], [500, 501]], [$fpImages->moveReplacedFromProtectedFolders(true), $in(40)]);

$fpSite->moveFails = true;
$fpSite->element(702, 'x', '2026-01-01 00:00:00', 40);
\craft\db\Query::$tables[$syncs][] = ['id' => 90, 'element_id' => 702, 'image_key' => "{$g}#replaced-90"];
check('failed moves: one warning for the page', ['Couldn’t move an old file to its Replaced folder, so a gallery may show both the old and new versions.'], $fpImages->moveReplacedFromProtectedFolders(false));

$reset();
$put($g, 'v0');
$page($g);
$put($g, 'v1', $after);
$fpSite->downloadFails = true;
$page($g);
check('a failed download leaves the gallery’s old picture', [[500], false], [$in(40), isset($fpFolders->paths[41])]);

$replaced($g, 1, false);
\craft\db\Query::$tables[$syncs][] = ['id' => 91, 'element_id' => 500, 'image_key' => '1/340/other.jpg'];
$fpImages->setProtectedFolderIds([40]);
$fpImages->moveReplacedFromProtectedFolders(false);
check('an element that also holds a current row never moves', [500, 501], $in(40));

$replaced($g, 1, false);
\craft\db\Query::$tables['{{%assets}}'][1]['folderId'] = 10;
// Another file of the gallery's, so the folder does hold a current row.
$fpSite->element(703, 'other-jpg', null, 40);
\craft\db\Query::$tables[$syncs][] = ['id' => 92, 'element_id' => 703, 'image_key' => '1/340/other.jpg'];
$fpImages->setProtectedFolderIds([40]);
$fpImages->moveReplacedFromProtectedFolders(false);
check('the current copy is elsewhere: the old one stays', [40, false], [\craft\elements\Asset::$store[500]->folderId, isset($fpFolders->paths[41])]);

$replaced($g, 1, false);
\craft\db\Query::$tables['{{%elements}}'][1]['dateDeleted'] = '2026-12-22 00:00:00';
$fpImages->setProtectedFolderIds([40]);
$fpImages->moveReplacedFromProtectedFolders(false);
check('the current copy is in the trash: the old one stays', false, isset($fpFolders->paths[41]));

check('wiring: each page batch drops the loaded list', true, $inOrder('jobs/ImportPagesJob.php', ['function beforeBatch(', 'imports->beginRun();', 'assetRekey->forgetFingerprints();', 'loadRun(']));
check('wiring: the sidebar shows both warnings under Notes, and stores only ContentiQ’s', true, $inOrder('controllers/CpController.php', ["'notes'      => \$notes,", 'WidgetSyncGuard::shownNotes($result[\'warnings\'] ?? [], $notes)', "'notes' => \$shownNotes"]));

echo "\nReplaced files — a locked page’s gallery\n";

$lockedImports = new \matrixcreate\contentiqimporter\services\ImportService();
\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = (object)['api' => $ciq, 'assetRekey' => $fpService, 'images' => $fpImages];
$lockedData = [
    'document' => ['path' => ['About']],
    'assets'   => [['key' => $g, 'url' => 'http://127.0.0.1/' . $g, 'filename' => basename($g), 'folder' => 'Team']],
    'blocks'   => [['type' => 'image_gallery', 'fields' => ['source' => 'folder', 'folder' => 'Team']]],
];
// A gallery block in Craft, its values as stored.
$galleryBlock = function (string|object $folder, int $owner = 90, string $source = 'folders'): object {
    // Page 90 is a live page; a test says what any other owner is.
    if ($owner === 90) {
        \craft\db\Query::$tables['{{%elements}}'][] = ['id' => 90, 'draftId' => null, 'revisionId' => null, 'dateDeleted' => null];
    }

    return new class($folder, $owner, $source) {
    public string $type = 'imageGallery';
    public bool $enabled = true;

    public function __construct(private string|object $folder, private int $owner, private string $source) {}

    public function getBehavior(string $name): object
    {
        return (object)['imageSource' => $this->source, 'assetFolder' => $this->folder];
    }

    public function getPrimaryOwnerId(): int
    {
        return $this->owner;
    }
};
};
// The locked page's entry, showing those blocks.
$entryShowing = fn (array $blocks, bool $fails = false) => new class($blocks, $fails) extends \craft\elements\Entry {
    public function __construct(private array $shown, private bool $fails)
    {
        $this->id = 90;
    }

    public function getFieldLayout(): object
    {
        return new class {
            public function getFieldByHandle(string $handle): ?object { return $handle === 'contentBlocks' ? new stdClass() : null; }
        };
    }

    public function getFieldValue(string $handle): object
    {
        if ($this->fails) {
            throw new RuntimeException('no such field');
        }

        return new class($this->shown) {
            private string $type = '';
            private bool $anyStatus = false;

            public function __construct(private array $blocks) {}

            public function status($status): static
            {
                $this->anyStatus = $status === null;

                return $this;
            }

            public function type(string $type): static
            {
                $this->type = $type;

                return $this;
            }

            public function all(): array { return array_values(array_filter($this->blocks, fn ($b) => $b->type === $this->type && ($this->anyStatus || $b->enabled))); }
        };
    }
};
$lockedSync = function (array $data, array $shown = [], bool $dryRun = false, ?\craft\elements\Entry $entry = null) use ($fpService, $fpImages, $lockedImports, $entryShowing): array {
    $fpService->run($dryRun);
    $fpService->setAsideReplaced($dryRun);
    $fpImages->forgetLockedGalleries();

    return $lockedImports->importPageAssetsOnly($data, $dryRun, $entry ?? $entryShowing($shown));
};
// The same page unlocked: its files, then the moves, as importPage() does them.
$unlockedSync = function (array $data) use ($fpService, $fpImages, $lockedImports): array {
    $fpService->run();
    $fpService->setAsideReplaced();
    $fpImages->forgetLockedGalleries();
    $config  = callPrivate($lockedImports, '_getConfig');
    $targets = callPrivate($lockedImports, '_preparePageAssetTargets', [$data, $config, false]);
    callPrivate($lockedImports, '_setGalleryFolders', [$data, $targets]);
    callPrivate($lockedImports, '_importPageAssets', [$data, $targets, false]);
    $fpImages->setProtectedFolderIds(callPrivate($lockedImports, '_resolveProtectedGalleryFolderIds', [$data['blocks'], $targets['pageFolder'], $targets['isSitemap'], false]));

    return $fpImages->moveReplacedFromProtectedFolders(false);
};
$folderUid = function (int $id): string {
    \craft\db\Query::$tables['{{%volumefolders}}'][] = ['id' => $id, 'uid' => "uid-{$id}"];

    return "uid-{$id}";
};
$folderOf = fn (int $assetId) => \craft\elements\Asset::$store[$assetId]->folderId;
// The page synced once while unlocked, so its gallery holds the file.
$seed = function (array $data) use ($reset, $put, $unlockedSync, $folderOf, $g): int {
    $reset();
    $put($g, 'v0');
    $unlockedSync($data);

    return $folderOf(500);
};
$heldOne = '1 file wasn’t added because this page is locked. Unlock it and sync to add it.';

$gallery = $seed($lockedData);
$put($g, 'v1', $after);
$fpDb->tables = [];
$out = $lockedSync($lockedData);
check('locked page: a replaced picture leaves its gallery exactly as it was, and is reported', [[500], 1, [$heldOne]], [$in($gallery), count(\craft\elements\Asset::$store), $out['warnings']]);
check('... and is in no count', [[0, 0, 0, 0], 1], [array_values($out['pageAssets']), $out['held']]);
check('locked page: nothing but the set-aside rows is written', ['{{%contentiq_asset_syncs}}'], array_keys($fpDb->tables));
$unlockedSync($lockedData);
check('... and unlocked, it catches up: the new picture, the old one in Replaced', [[501], $fpFolders->paths[$gallery] . '/Replaced'], [$in($gallery), $fpFolders->paths[$folderOf(500)] ?? null]);

$gallery = $seed($lockedData);
$out = $lockedSync($lockedData);
check('locked page, unchanged: the file already there is reused, and nothing is reported', [[500], 1, []], [$in($gallery), $out['pageAssets']['reused'], $out['warnings']]);

// ContentiQ removed the gallery since: Craft still shows the folder.
$gallery = $seed($lockedData);
$put($g, 'v1', $after);
$out = $lockedSync(['blocks' => []] + $lockedData, [$galleryBlock($folderUid($gallery))]);
check('the export has no gallery but the entry does: the folder is as it was', [[500], [$heldOne]], [$in($gallery), $out['warnings']]);
$gallery = $seed($lockedData);
$put($g, 'v1', $after);
$lockedSync(['blocks' => []] + $lockedData, [$galleryBlock(new \craft\models\VolumeFolder($gallery, 1))]);
check('... the same when the field gives a folder object', [500], $in($gallery));
$gallery = $seed($lockedData);
$put($g, 'v1', $after);
$out = $lockedSync(['blocks' => []] + $lockedData, [$galleryBlock($folderUid($gallery), source: 'images')]);
check('a gallery of picked images freezes no folder', [2, []], [count($in($gallery)), $out['warnings']]);

// Moved out of the gallery folder in ContentiQ.
$movedOut = $lockedData;
unset($movedOut['assets'][0]['folder']);
$gallery = $seed($lockedData);
$out = $lockedSync($movedOut, [$galleryBlock($folderUid($gallery))]);
check('a file moved out of the gallery in ContentiQ stays in it', [[500], [0, 1, 0, 0], []], [$in($gallery), array_values($out['pageAssets']), $out['warnings']]);
$unlockedSync(['blocks' => []] + $movedOut);
check('... and moves once unlocked', [], $in($gallery));

// Replaced and moved out, the new copy fetched by another page.
$gallery = $seed($lockedData);
$put($g, 'v1', $after);
$fpService->setAsideReplaced();
$fpSite->element(600, 'shared-jpg', null, 10);
\craft\db\Query::$tables[$syncs][] = ['id' => 80, 'element_id' => 600, 'image_key' => $g, 'source_sha256' => hash('sha256', 'v1')];
$lockedSync($movedOut);
check('locked page, the current copy elsewhere: the gallery keeps the old one', [500], $in($gallery));
$fpImages->setProtectedFolderIds([$gallery]);
$fpImages->setListedPlaces([$g => [$gallery]]);
$fpImages->moveReplacedFromProtectedFolders(false);
check('listed in this very folder, the current copy elsewhere: stays', [500], $in($gallery));
$fpImages->setListedPlaces([$g => [10]]);
$fpImages->moveReplacedFromProtectedFolders(false);
check('listed elsewhere, the current copy there: the old one leaves the gallery', [], $in($gallery));

// A new file for the gallery, listed twice.
$added = $lockedData;
$extra = '1/340/new.jpg';
$added['assets'][]        = ['key' => $extra, 'url' => 'http://127.0.0.1/' . $extra, 'filename' => 'new.jpg', 'folder' => 'Team'];
$added['linked_assets'][] = ['key' => $extra, 'url' => 'http://127.0.0.1/' . $extra, 'filename' => 'new.jpg', 'mime' => 'image/jpeg'];
$gallery = $seed($lockedData);
$put($extra, 'new');
$second = '1/340/second.jpg';
$put($second, 'second');
$added['assets'][] = ['key' => $second, 'url' => 'http://127.0.0.1/' . $second, 'filename' => 'second.jpg', 'folder' => 'Team'];
unset($added['linked_assets']);
$out = $lockedSync($added);
check('new files aren’t added to a locked page’s gallery', [[500], 1, ['2 files weren’t added because this page is locked. Unlock it and sync to add them.']], [$in($gallery), $fpSite->saved, $out['warnings']]);

// The gallery shows the page's own folder.
$flatData = ['document' => ['path' => ['About']], 'blocks' => [], 'assets' => [['key' => $g, 'url' => 'http://127.0.0.1/' . $g, 'filename' => basename($g)]]];
$pageId = $seed($flatData);
$put($extra, 'new');
$linked = $flatData;
$linked['assets'][]      = ['key' => $extra, 'url' => 'http://127.0.0.1/' . $extra, 'filename' => 'new.jpg'];
$linked['linked_assets'] = [['key' => $extra, 'url' => 'http://127.0.0.1/' . $extra, 'filename' => 'new.jpg', 'mime' => 'image/jpeg']];
$out = $lockedSync($linked, [$galleryBlock($folderUid($pageId))]);
check('the gallery folder is the page’s own: nothing enters, and a file listed twice counts once', [[500], 1, [$heldOne]], [$in($pageId), $fpSite->saved, $out['warnings']]);

// Everything that isn't a gallery's is filed and counted as before.
$mixed = $lockedData;
$other = '1/340/other.jpg';
$doc   = '1/340/guide.pdf';
$mixed['assets'][] = ['key' => $other, 'url' => 'http://127.0.0.1/' . $other, 'filename' => 'other.jpg', 'folder' => 'Spare'];
$mixed['files']    = [['key' => $doc, 'url' => 'http://127.0.0.1/' . $doc, 'filename' => 'guide.pdf']];
$gallery = $seed($lockedData);
$put($g, 'v1', $after);
$put($other, 'other');
$put($doc, 'pdf');
$out = $lockedSync($mixed, [$galleryBlock($folderUid($gallery))]);
check('files outside the gallery folders are still filed and counted', [[500], 1, 1, [$heldOne]], [$in($gallery), $out['pageAssets']['created'], $out['pageFiles']['created'], $out['warnings']]);

$gallery = $seed($lockedData);
$put($g, 'v1', $after);
$fpDb->writes = [];
$out = $lockedSync($added, [], true);
check('dry run: nothing written, the gallery as it was, new files reported and not counted', [[500], [], 0, true], [$in($gallery), $fpDb->writes, $out['pageAssets']['created'], str_contains(implode(' ', $out['warnings']), 'files weren’t added')]);

// The entry's galleries can't be read.
$gallery = $seed($lockedData);
$put($g, 'v1', $after);
$put($doc, 'pdf');
$out = $lockedSync(['files' => $mixed['files']] + $added, entry: $entryShowing([], true));
check('galleries unreadable: none of the page’s images are filed, its documents are', [[500], 0, 1, ['This locked page’s images weren’t added because its galleries couldn’t be checked. Sync again to add them.']], [$in($gallery), $out['pageAssets']['created'], $out['pageFiles']['created'], $out['warnings']]);

// Another page fetched the new copy while this one was locked; now unlocked.
$gallery = $seed($lockedData);
$put($g, 'v1', $after);
$fpService->setAsideReplaced();
$fpFolders->paths[50] = 'contentiq/other';
$fpSite->element(600, 'a-long-gallery-name-jpg', null, 50);
\craft\db\Query::$tables[$syncs][] = ['id' => 80, 'element_id' => 600, 'image_key' => $g, 'source_sha256' => hash('sha256', 'v1')];
$warnings = $unlockedSync($lockedData);
check('unlocked after another page fetched the copy: it comes in though the names clash, the old one leaves', [[600], $fpFolders->paths[$gallery] . '/Replaced', []], [$in($gallery), $fpFolders->paths[$folderOf(500)] ?? null, $warnings]);

echo "\nReplaced files — a refused file in a gallery folder\n";

echo "\nReplaced files — moved out of the gallery folder, and replaced\n";

// The page's own file list and gallery block, unlocked.
$movedOut = function (bool $downloadFails = false) use ($seed, $put, $fpSite, $unlockedSync, $lockedData, $g, $after): int {
    $gallery = $seed($lockedData);
    $put($g, 'v1', $after);
    $fpSite->downloadFails = $downloadFails;
    $data = $lockedData;
    unset($data['assets'][0]['folder']);
    $unlockedSync($data);

    return $gallery;
};
$gallery = $movedOut();
check('replaced and moved out of the folder: the old copy leaves the gallery', [[], 'contentiq/about/team/Replaced'], [$in($gallery), $fpFolders->paths[$folderOf(500)] ?? null]);
$gallery = $movedOut(true);
check('... but not before the new copy exists', [500], $in($gallery));

// Two set-aside copies of one very long key, and no current copy.
$long = '1/' . str_repeat('a', 243) . '/pic.jpg';
$reset();
foreach ([700, 701] as $id) {
    $rowId = $fpDb->nextRow++;
    $fpSite->element($id, "pic-{$id}", null, 40);
    \craft\db\Query::$tables[$syncs][] = ['id' => $rowId, 'element_id' => $id, 'image_key' => AssetFingerprint::asideKey($long, $rowId)];
}
$fpImages->setProtectedFolderIds([40]);
$fpImages->setListedPlaces([$long => [10]]);
$fpImages->moveReplacedFromProtectedFolders(false);
check('two set-aside copies of a very long key, no current one: nothing moves', [700, 701], $in(40));
$fpImages->setListedPlaces([]);

// The locked-page run prepared its own page folder: back to folder 10.
$setPrivate($fpImages, ['_volume' => new \craft\models\Volume(1), '_folder' => $pageFolder, '_relocate' => false, '_legacyFolderPath' => null]);

// One sync of a gallery page whose file list holds $key (folder 40).
$refusedSync = function (bool $downloadFails = false) use ($page, $fpSite, $g): array {
    $fpSite->downloadFails = $downloadFails;

    return $page($g);
};
$oldFile = function (int $folderId = 40) use ($reset, $put, $fpSite, $g, $after): void {
    $reset();
    $put($g, 'new', $after, $after);
    $fpSite->element(700, basename($g) === 'a-long-gallery-name.jpg' ? 'a-long-gallery-name-jpg' : basename($g), '2026-11-01 00:00:00', $folderId);
};
$rowsFor = fn (int $elementId) => array_values(array_column(array_filter(\craft\db\Query::$tables[$syncs], fn ($row) => $row['element_id'] === $elementId), 'image_key'));
$oldFile();
$warnings = $refusedSync();
check('refused and in the gallery folder: moved to Replaced once the new copy is there', [[500], 'contentiq/page/gallery/Replaced', []], [$in(40), $fpFolders->paths[\craft\elements\Asset::$store[700]->folderId] ?? null, $warnings]);
check('refused: its row is a set-aside row under the row’s own id', ["{$g}#replaced-1"], $rowsFor(700));
$oldFile();
$refusedSync(true);
check('refused, and the download fails: it stays, with its row', [[700], ["{$g}#replaced-1"]], [$in(40), $rowsFor(700)]);
$refusedSync(true);
check('... a second failed sync writes no second row', ["{$g}#replaced-1"], $rowsFor(700));
$refusedSync();
check('... and the next good one moves it, with nothing held in memory', [[500], ["{$g}#replaced-1"], 1], [$in(40), $rowsFor(700), $fpSite->saved]);
$oldFile();
$fpSite->moveFails = true;
$refusedSync();
$fpSite->moveFails = false;
$refusedSync();
check('refused, and the move fails: tried again on the next sync', [500], $in(40));
$oldFile();
$refusedSync(true);
$fpService->run();
check('the row is left alone by the other readers', [null, ["{$g}#replaced-1"]], [$fpService->setAsideReplaced(), $rowsFor(700)]);

$oldFile(10);
$put($g, 'new', $after, $after);
$fpImages->setProtectedFolderIds([]);
$fpImages->setGalleryFolderIds([40]);
$fpImages->importFromField(['key' => $g, 'url' => 'http://127.0.0.1/' . $g, 'filename' => basename($g)]);
check('refused outside a gallery folder: no row', [], $rowsFor(700));
$oldFile();
$fpImages->setGalleryFolderIds([40]);
$fpImages->importFromField(['key' => $g, 'url' => 'http://127.0.0.1/' . $g, 'filename' => basename($g)], true, folderPathOverride: 'contentiq/page/gallery');
check('refused: nothing on a dry run', [], $rowsFor(700));

// The rename to the set-aside key fails: the insert goes with it.
$oldFile();
$fpDb->refuseRow = 1;
$refusedSync();
check('refusal row: a failed rename leaves no passing key, and the import carries on', [[$g], [], [700, 500]], [$keys(), $rowsFor(700), $in(40)]);

// A set-aside key is told by its ending, whatever number it carries: a long key
// is shortened, so another of its copies would rebuild to match it.
$longKey = '1/' . str_repeat('a', 243) . '/pic.jpg';
check('a long key’s copies are never each other’s current one', [], AssetFingerprint::replacedElementIds([
    ['id' => 1, 'element_id' => 700, 'image_key' => AssetFingerprint::asideKey($longKey, 1)],
    ['id' => 2, 'element_id' => 701, 'image_key' => AssetFingerprint::asideKey($longKey, 9)],
]));

echo "\nReplaced files — one failed move does not stop the rest\n";

$two = function () use ($reset, $fpSite, $fpDb, $fpFolders, $syncs): void {
    $reset();

    foreach ([['a.jpg', 700, 701], ['b.jpg', 702, 703]] as [$name, $old, $current]) {
        $fpSite->element($old, $name, null, 40);
        $fpSite->element($current, "{$name}-new", null, 40);
        $rowId = $fpDb->nextRow++;
        \craft\db\Query::$tables[$syncs][] = ['id' => $rowId, 'element_id' => $old, 'image_key' => "1/340/{$name}#replaced-{$rowId}"];
        \craft\db\Query::$tables[$syncs][] = ['id' => $fpDb->nextRow++, 'element_id' => $current, 'image_key' => "1/340/{$name}"];
    }
};
$two();
$fpSite->moveThrows = 700;
$fpImages->setProtectedFolderIds([40]);
$warnings = $fpImages->moveReplacedFromProtectedFolders(false);
check('one asset throws: the other still moves, one warning', [[700, 701, 703], 1], [$in(40), count($warnings)]);
$fpSite->moveThrows = 0;

echo "\nReplaced files — a gallery picture a block also uses\n";

// The gallery's file list holds another picture; the shared one comes by a block.
$s = '1/340/shared.jpg';
$sharedSync = function (bool $gallery = true) use ($fpService, $fpImages, $s): void {
    $fpService->run();
    $fpService->setAsideReplaced();
    $fpImages->setProtectedFolderIds($gallery ? [40] : []);
    $fpImages->importFromField(['key' => $s, 'url' => 'http://127.0.0.1/' . $s, 'filename' => 'shared.jpg']);
    $fpImages->moveReplacedFromProtectedFolders(false);
};
$inGallery = function () use ($reset, $put, $fpSite, $fpDb, $syncs, $s): void {
    $reset();
    $put($s, 'v0');
    $fpSite->element(700, 'shared-jpg', '2026-12-10 12:00:00', 40);
    \craft\db\Query::$tables[$syncs][] = ['id' => $fpDb->nextRow++, 'element_id' => 700, 'image_key' => $s, 'source_sha256' => hash('sha256', 'v0')];
};
$inGallery();
$sharedSync();
check('shared, never replaced: the gallery’s copy is used and nothing moves', [[700], 0, false], [$in(40), $fpSite->saved, isset($fpFolders->paths[41])]);
$put($s, 'v1', $after);
$sharedSync();
check('shared, replaced once: the new copy goes into the gallery folder, the old into Replaced', [[500], [700], []], [$in(40), $in(41), $in(10)]);
$sharedSync();
check('... and the next sync leaves it there', [[500], 1], [$in(40), $fpSite->saved]);
$put($s, 'v2', $after);
$sharedSync();
check('shared, replaced twice: the same again', [[501], [700, 500], []], [$in(40), $in(41), $in(10)]);

$inGallery();
$put($s, 'v1', $after);
$fpSite->downloadFails = true;
$sharedSync();
check('shared, download fails: the gallery keeps the old picture', [700], $in(40));
$fpSite->downloadFails = false;
$sharedSync();
check('... and the next sync swaps it', [[500], [700]], [$in(40), $in(41)]);

$inGallery();
$put($s, 'v1', $after);
$sharedSync(false);
check('replaced, on a page with no such gallery: the new copy goes to the page’s folder', [[500], [700]], [$in(10), $in(40)]);

$reset();
$put($s, 'v0');
$put('1/340/other.jpg', 'x');
$sharedSync();
check('a picture never imported before goes to the page’s folder', [[500], []], [$in(10), $in(40)]);

$reset();
$put($s, 'v1', $after);
$fpSite->element(700, 'x-jpg', '2026-01-01 00:00:00', 10);
\craft\db\Query::$tables[$syncs][] = ['id' => 94, 'element_id' => 700, 'image_key' => "{$s}#replaced-94"];
$sharedSync();
check('set-aside copy outside the gallery folders: the new one is not redirected', [[700, 500], []], [$in(10), $in(40)]);

// Only the picture that was replaced is redirected, and only a block's.
$inGallery();
\craft\db\Query::$tables[$syncs][0]['image_key'] = '1/340/other.jpg#replaced-1';
$sharedSync();
check('another key’s set-aside copy in the gallery redirects nothing', [[500], [700]], [$in(10), $in(40)]);

foreach (['a file-list item with its own folder' => ['folderPathOverride' => 'contentiq/page/other'], 'a linked file' => ['keepInPlace' => true]] as $case => $arguments) {
    $inGallery();
    $put($s, 'v1', $after);
    $fpService->setAsideReplaced();
    $fpImages->setProtectedFolderIds([40]);
    $fpImages->importFromField(['key' => $s, 'url' => 'http://127.0.0.1/' . $s, 'filename' => 'shared.jpg'], ...$arguments);
    check("{$case} is never redirected into the gallery", [700], $in(40));
}

// Another page fetched the new copy first: it is in that page's folder.
$fetched = function (string $name = 'shared-jpg') use ($inGallery, $put, $fpSite, $fpFolders, $fpDb, $fpService, $syncs, $s, $after): void {
    $inGallery();
    $put($s, 'v1', $after);
    $fpService->setAsideReplaced();
    $fpFolders->paths[50] = 'contentiq/other';
    $fpSite->element(600, $name, null, 50);
    \craft\db\Query::$tables[$syncs][] = ['id' => 80, 'element_id' => 600, 'image_key' => $s, 'source_sha256' => hash('sha256', 'v1')];
};
$setPrivate($fpImages, ['_relocate' => true]);
$fetched();
$sharedSync();
check('fetched by another page first: moved into the gallery, not the page’s folder, though the names clash', [[600], [700], [], 0], [$in(40), $in((int)array_search('contentiq/page/gallery/Replaced', $fpFolders->paths, true)), $in(10), $fpSite->saved]);
$sharedSync();
check('... and stays there', [600], $in(40));
$fetched();
$fpService->setAsideReplaced();
$sharedSync(false);
check('the same on a page with no such gallery: moved to its own folder, as before', [[600], [700]], [$in(10), $in(40)]);
$inGallery();
$fpSite->element(600, 'x-jpg', null, 50);
\craft\db\Query::$tables[$syncs] = [['id' => 80, 'element_id' => 600, 'image_key' => $s, 'source_sha256' => hash('sha256', 'v0')]];
$sharedSync();
check('a picture that was not replaced moves to the page’s folder, as today', [[600], [700]], [$in(10), $in(40)]);
// The current copy sits in ANOTHER page's gallery folder: R9 knows only this page's.
$fetched();
$fpFolders->paths[50] = 'contentiq/other/gallery';
$sharedSync();
check('from another page’s gallery folder: comes to the gallery that showed the old one', [[600], []], [$in(40), $in(50)]);
$setPrivate($fpImages, ['_relocate' => false]);

// Documents are never redirected: no gallery shows one.
$inGallery();
$doc = '1/340/guide.pdf';
$put($doc, 'pdf', $after);
\craft\db\Query::$tables[$syncs][0]['image_key'] = "{$doc}#replaced-1";
$setPrivate($fpImages, ['_documentVolume' => new \craft\models\Volume(1), '_documentFolder' => $pageFolder]);
$fpImages->setProtectedFolderIds([40]);
$fpImages->importFile(['key' => $doc, 'url' => 'http://127.0.0.1/' . $doc, 'filename' => 'guide.pdf']);
check('a document is never redirected into a gallery folder', [[500], [700]], [$in(10), $in(40)]);

echo "\nLocked pages’ galleries — another page’s sync\n";

// Folder 40 is shown by page 90's gallery; a shared picture sits in it.
$lockedElsewhere = function (?int $locked = 1) use ($reset, $put, $fpSite, $fpDb, $syncs, $galleryBlock, $folderUid, $s): void {
    $reset();
    $put($s, 'v0');
    $fpSite->element(700, 'shared-jpg', '2026-12-10 12:00:00', 40);
    \craft\db\Query::$tables[$syncs][] = ['id' => $fpDb->nextRow++, 'element_id' => 700, 'image_key' => $s, 'source_sha256' => hash('sha256', 'v0')];
    \craft\elements\Entry::$blocks = [$galleryBlock($folderUid(40))];

    if ($locked !== null) {
        \craft\db\Query::$tables['{{%contentiq_entry_syncs}}'] = [['element_id' => 90, 'locked' => $locked]];
    }
};
$shared = ['key' => $s, 'url' => 'http://127.0.0.1/' . $s, 'filename' => 'shared.jpg'];
$setPrivate($fpImages, ['_volume' => new \craft\models\Volume(1), '_folder' => $pageFolder, '_relocate' => true, '_legacyFolderPath' => null]);
$fpImages->setProtectedFolderIds([]);
$fpImages->setGalleryFolderIds([]);

$lockedElsewhere();
$result = $fpImages->importFromField($shared);
check('another page’s block: the picture stays in the locked gallery, and the block gets it', [700, false, 40], [$result['id'], $result['relocated'], $folderOf(700)]);
$fpFolders->paths[50] = 'contentiq/other';
$fpImages->importFromField($shared, folderPathOverride: 'contentiq/other');
check('a file moved to another page in ContentiQ stays too', 40, $folderOf(700));
$lockedElsewhere(null);
$fpImages->importFromField($shared);
check('a page with no sync row protects nothing', 10, $folderOf(700));
$lockedElsewhere(0);
$fpImages->importFromField($shared);
check('an unlocked page’s shared picture still moves, as before', 10, $folderOf(700));

$lockedElsewhere();
$library = '1/_library/team.jpg';
\craft\db\Query::$tables[$syncs][0]['image_key'] = $library;
$result = $fpImages->importUnfiled(['key' => $library, 'url' => 'http://127.0.0.1/' . $library, 'filename' => 'team.jpg'], true);
check('moved to Unsorted: it stays, and the report says why', [40, '“team-jpg” wasn’t moved because a locked page’s gallery shows it. Unlock that page, then sync with “Also import Unsorted files” ticked.'], [$folderOf(700), $result['warning']]);

$lockedElsewhere();
$fpSite->element(701, 'two-jpg', null, 40);
\craft\db\Query::$tables[$syncs][] = ['id' => 81, 'element_id' => 701, 'image_key' => '1/340/two.jpg'];
$two = ['key' => '1/340/two.jpg', 'url' => 'http://127.0.0.1/1/340/two.jpg', 'filename' => 'two.jpg'];
$fpImages->importFromField($shared);
$fpImages->importFromField($two);
$fpImages->importFromField($shared);
check('the locked galleries are read once, however many moves', 1, \craft\elements\Entry::$blockReads);
$fpImages->forgetLockedGalleries();
$fpImages->importFromField($shared);
check('... and afresh for the next run or batch', 2, \craft\elements\Entry::$blockReads);
$lockedElsewhere(0);
$fpImages->importFromField($shared, folderPathOverride: 'contentiq/page/gallery');
check('nothing to move or download, nothing read', 0, \craft\elements\Entry::$blockReads);

$lockedElsewhere(0);
\craft\elements\Entry::$blockReadFails = true;
$fpImages->importFromField($shared);
check('galleries unreadable: nothing is moved', 40, $folderOf(700));

// This page's own folder gallery wants the picture the locked page shows.
$lockedElsewhere();
$fpFolders->paths[50] = 'contentiq/other';
$fpImages->setGalleryFolderIds([50]);
$fpImages->setProtectedFolderIds([50]);
$fpImages->importFromField($shared, folderPathOverride: 'contentiq/other');
check('wanted by this page’s own gallery: one line in the report', [40, ['1 image isn’t in this page’s gallery because a locked page’s gallery shows it. Unlock that page, then sync this one again.']], [$folderOf(700), $fpImages->moveReplacedFromProtectedFolders(false)]);
$fpSite->element(701, 'two-jpg', null, 40);
\craft\db\Query::$tables[$syncs][] = ['id' => 81, 'element_id' => 701, 'image_key' => '1/340/two.jpg'];
$fpImages->importFromField($two, folderPathOverride: 'contentiq/other');
check('... still one line for two', ['2 images aren’t in this page’s gallery because a locked page’s gallery shows them. Unlock that page, then sync this one again.'], $fpImages->moveReplacedFromProtectedFolders(false));
$fpImages->setProtectedFolderIds([]);
$fpImages->setGalleryFolderIds([]);
$setPrivate($fpImages, ['_relocate' => false, '_frozenFolderIds' => [], '_keptFromGalleries' => []]);

echo "\nReplaced files — a disabled gallery block still shows its folder\n";

$gallery  = $seed($lockedData);
$put($g, 'v1', $after);
$disabled = $galleryBlock($folderUid($gallery));
$disabled->enabled = false;
$out = $lockedSync(['blocks' => []] + $lockedData, [$disabled]);
check('a disabled gallery block protects its folder too', [[500], [$heldOne]], [$in($gallery), $out['warnings']]);

// A file already in the frozen folder with no row of its own.
$frozenHolds = function (string $created) use ($reset, $put, $fpSite, $lockedSync, $lockedData, $galleryBlock, $folderUid, $g): array {
    $reset();
    $put($g, 'v0');
    $fpSite->element(700, 'a-long-gallery-name-jpg', $created, 40);

    return $lockedSync(['blocks' => []] + ['assets' => [['key' => $g, 'url' => 'http://127.0.0.1/' . $g, 'filename' => 'a-long-gallery-name.jpg', 'folder' => 'gallery']], 'document' => ['path' => ['page']]] + $lockedData, [$galleryBlock($folderUid(40))]);
};
$fpFolders->paths = [10 => 'contentiq/page', 30 => 'contentiq', 40 => 'contentiq/page/gallery'];
$out = $frozenHolds('2026-12-10 12:00:00');
check('already in the locked folder under its name: not counted as not added', [0, []], [$out['held'], $out['warnings']]);
$out = $frozenHolds('2026-01-01 00:00:00');
check('... but an older file of that name isn’t the one wanted', [1, [$heldOne]], [$out['held'], $out['warnings']]);

echo "\nReplaced files — this run’s own pages aren’t locked\n";

$setPrivate($fpImages, ['_volume' => new \craft\models\Volume(1), '_folder' => $pageFolder, '_relocate' => true, '_legacyFolderPath' => null, '_frozenFolderIds' => [], '_keptFromGalleries' => [], '_diverted' => [], '_ownEntryId' => null]);
$fpImages->setProtectedFolderIds([]);
$fpImages->setGalleryFolderIds([]);

$run = '{{%contentiq_sync_pages}}';
$page90 = ['run_id' => 7, 'status' => 'imported', 'entry_id' => 90, 'result' => json_encode(['success' => true])];
\craft\db\Query::$tables[$run] = [
    $page90,
    ['entry_id' => 91, 'result' => json_encode(['success' => false])] + $page90,
    ['entry_id' => 92, 'result' => json_encode(['success' => true, 'skippedLocked' => true])] + $page90,
    ['entry_id' => 93, 'status' => 'skipped_locked'] + $page90,
    ['entry_id' => 94, 'run_id' => 6] + $page90,
    ['entry_id' => null] + $page90,
];
check('the run’s synced pages: written, successful, this run only', [90], (new \matrixcreate\contentiqimporter\services\SyncRunService())->syncedEntryIds(7));

$lockedElsewhere(1);
$fpImages->forgetLockedGalleries([90]);
$fpImages->importFromField($shared);
check('a page synced earlier in this run isn’t locked, though its row now says so', 10, $folderOf(700));
$lockedElsewhere(null);
$fpImages->importFromField($shared);
$fpImages->addRunEntry(90);
$fpImages->importFromField($shared);
check('a page created in this run is let go, after the list was read too', 10, $folderOf(700));

$lockedElsewhere(null);
$fpImages->setOwnEntry(90);
$fpImages->importFromField($shared);
check('the page’s own entry doesn’t count, with no sync row yet', 10, $folderOf(700));
$fpImages->setOwnEntry(null);

$lockedElsewhere(null);
\craft\elements\Entry::make(90, 'pages', 'own-page');
callPrivate($lockedImports, '_setGalleryFolders', [['document' => ['slug' => 'own-page'], 'blocks' => []], ['pageFolder' => 'contentiq/page', 'isSitemap' => true]]);
$fpImages->importFromField($shared);
check('... and both written paths name it before the files are filed', 10, $folderOf(700));
$fpImages->setOwnEntry(null);
unset(\craft\elements\Entry::$store[90]);

check('wiring: all four written saves add the page to the run', 4, substr_count($importSource = file_get_contents(__DIR__ . '/../src/services/ImportService.php'), 'images->addRunEntry('));
// The Unsorted pass itself, after the lock step has locked this run's page.
$lockedElsewhere(1);
$library = '1/_library/team.jpg';
\craft\db\Query::$tables[$syncs][0]['image_key'] = $library;
\craft\db\Query::$tables[$run] = [$page90];
$jobRuns->step  = 'unsorted';
$jobRuns->state = [];
$jobRunImports = new class($fpImages) {
    public ?array $result = null;

    public function __construct(private object $images) {}

    public function importUnsortedFile(array $item): array
    {
        $this->result = $this->images->importUnfiled($item, true);

        return ['outcome' => 'here', 'reason' => null, 'warning' => $this->result['warning']];
    }
};
$jobApi->pages = [$ok([['id' => 1, 'key' => $library, 'url' => 'http://127.0.0.1/' . $library, 'filename' => 'team.jpg']], null)];
$jobPlugin = (object)['api' => $jobApi, 'imports' => $jobRunImports, 'images' => $fpImages, 'syncRuns' => $jobRuns];
// The job reads its queue settings when it pushes the report.
$fpApp       = \Craft::$app;
\Craft::$app = new class($fpApp) {
    public object $config;
    public function __construct(private object $app)
    {
        $this->config = new class {
            public function getConfigFromFile(string $name): array { return []; }
        };
    }
    public function __call(string $name, array $args): mixed { return $this->app->$name(...$args); }
};
callPrivate(new UnsortedFilesJob(['runId' => 7]), '_run', [$jobPlugin, $jobRuns]);
\Craft::$app = $fpApp;
check('the Unsorted pass moves a file out of a page synced in the same run', [10, null], [$folderOf(700), $jobRunImports->result['warning'] ?? null]);

echo "\nReplaced files — the report says only what is true\n";

$unsorted = fn () => $fpImages->importUnfiled(['key' => $library, 'url' => 'http://127.0.0.1/' . $library, 'filename' => 'team.jpg'], true);
$elsewhere = function (?int $locked) use ($lockedElsewhere, $syncs, $library): void {
    $lockedElsewhere($locked);
    \craft\db\Query::$tables[$syncs][0]['image_key'] = $library;
};
$elsewhere(null);
check('a page with no sync row holds nothing back from Unsorted', null, $unsorted()['warning']);
$elsewhere(1);
\craft\elements\Entry::$blockReadFails = true;
check('unreadable, Unsorted', '“team-jpg” wasn’t moved because locked galleries couldn’t be checked. Sync again with “Also import Unsorted files” ticked.', $unsorted()['warning']);

$wanted = function (?int $locked, bool $unreadable = false) use ($lockedElsewhere, $fpImages, $fpFolders, $shared, $setPrivate): array {
    $lockedElsewhere($locked);
    \craft\elements\Entry::$blockReadFails = $unreadable;
    $setPrivate($fpImages, ['_keptFromGalleries' => [], '_diverted' => []]);
    $fpFolders->paths[50] = 'contentiq/other';
    $fpImages->setGalleryFolderIds([50]);
    $fpImages->importFromField($shared, folderPathOverride: 'contentiq/other');

    return $fpImages->folderWarnings();
};
check('unreadable: the gallery couldn’t be updated, not “a locked page shows it”', ['This page’s gallery couldn’t be updated because locked galleries couldn’t be checked. Sync again to update it.'], $wanted(1, true));
check('wanted here, shown by a never-synced page: it comes', [], $wanted(null));
$fpImages->setGalleryFolderIds([]);

echo "\nReplaced files — nothing leaves or enters a locked gallery’s folder\n";

// Folder 40: this page's gallery and page 90's. It holds an old copy and the current one.
$sharedFolder = function (?int $locked, ?int $own = null) use ($lockedElsewhere, $fpSite, $fpDb, $fpImages, $syncs, $s, $setPrivate): array {
    $lockedElsewhere($locked);
    $setPrivate($fpImages, ['_keptFromGalleries' => [], '_diverted' => []]);
    $fpSite->element(701, 'old-jpg', null, 40);
    \craft\db\Query::$tables[$syncs][] = ['id' => 90, 'element_id' => 701, 'image_key' => "{$s}#replaced-90"];
    $fpImages->setProtectedFolderIds([40]);
    $fpImages->setOwnEntry($own);
    $warnings = $fpImages->moveReplacedFromProtectedFolders(false);
    $fpImages->setOwnEntry(null);
    $fpImages->setProtectedFolderIds([]);

    return $warnings;
};
$warnings = $sharedFolder(1);
check('the old copy stays in a folder a locked gallery shows too, and the report says so', [40, ['An old file stayed in this page’s gallery folder because a locked page’s gallery shows that folder too. Unlock that page, then sync this one again.']], [$folderOf(701), $warnings]);
$warnings = $sharedFolder(null);
check('... a never-synced page’s is no reason to stay', [true, []], [$folderOf(701) !== 40, $warnings]);
$warnings = $sharedFolder(null, 90);
check('... the page’s own gallery is no reason to stay', [true, []], [$folderOf(701) !== 40, $warnings]);

$new = ['key' => '1/340/new.jpg', 'url' => 'http://127.0.0.1/1/340/new.jpg', 'filename' => 'new.jpg'];
$diverted = function (array $shownFolders, array $frozen = []) use ($lockedElsewhere, $put, $fpImages, $fpFolders, $folderUid, $galleryBlock, $new, $setPrivate): array {
    $lockedElsewhere(1);
    $put($new['key'], 'v0');
    foreach (array_diff($shownFolders, [40]) as $folderId) {
        \craft\elements\Entry::$blocks[] = $galleryBlock($folderUid($folderId));
    }
    $setPrivate($fpImages, ['_keptFromGalleries' => [], '_diverted' => [], '_frozenFolderIds' => $frozen]);
    $result = $fpImages->importFromField($new, folderPathOverride: 'contentiq/page/gallery');
    $setPrivate($fpImages, ['_frozenFolderIds' => []]);

    return [$fpFolders->paths[\craft\elements\Asset::$store[$result['id']]->folderId], $fpImages->folderWarnings()];
};
$divertedOne = ['1 file isn’t in its usual folder because a locked page’s gallery shows that folder. Unlock that page, then sync this one again.'];
check('a download keeps out of a locked gallery’s folder: the page’s own folder, and a line', ['contentiq/page', $divertedOne], $diverted([40]));
check('... the page’s folder shown too: a folder inside, so the field still gets its image', ['contentiq/page/gallery/New files', $divertedOne], $diverted([40, 10]));
check('... never into one of this locked page’s own frozen folders', 'contentiq/page/gallery/New files', $diverted([40], [10])[0]);

$elsewhere(1);
$setPrivate($fpImages, ['_folder' => new \craft\models\VolumeFolder(40)]);
\craft\db\Query::$tables[$syncs] = [];
$put($library, 'v0');
$held = $unsorted();
check('an Unsorted download is held and reported', [null, 'A locked page’s gallery shows its folder. Unlock that page, then sync with “Also import Unsorted files” ticked.', 0], [$held, $fpImages->getLastError(), $fpSite->saved]);
$setPrivate($fpImages, ['_folder' => $pageFolder]);

$lockedElsewhere(1);
$setPrivate($fpImages, ['_diverted' => []]);
\craft\db\Query::$tables[$syncs][0]['element_id'] = 702;
$fpSite->element(702, 'shared-jpg', null, 10);
$result = $fpImages->importFromField($shared, folderPathOverride: 'contentiq/page/gallery');
check('an existing file isn’t moved into one either', [702, 10, $divertedOne], [$result['id'], $folderOf(702), $fpImages->folderWarnings()]);
$setPrivate($fpImages, ['_diverted' => []]);

$lockedElsewhere(1);
$put('1/340/guide.pdf', 'v0');
$setPrivate($fpImages, ['_documentVolume' => new \craft\models\Volume(1), '_documentFolder' => $pageFolder, '_diverted' => []]);
\craft\elements\Entry::$blockReadFails = true;
$result = $fpImages->importFile(['key' => '1/340/guide.pdf', 'url' => 'http://127.0.0.1/1/340/guide.pdf', 'filename' => 'guide.pdf']);
check('galleries unreadable: a document still goes to its own folder', [10, []], [$folderOf($result['id']), $fpImages->folderWarnings()]);

echo "\nReplaced files — a move that doesn’t happen is said\n";

// The legacy flat folder's file joins a gallery folder that has its name already.
$lockedElsewhere(0);
$setPrivate($fpImages, ['_legacyFolderPath' => 'contentiq']);
$fpImages->setGalleryFolderIds([40]);
$legacy = ['key' => '1/340/legacy.jpg', 'url' => 'http://127.0.0.1/1/340/legacy.jpg', 'filename' => 'legacy.jpg'];
$put($legacy['key'], 'v0');
$fpSite->element(710, 'legacy-jpg', null, 30);
$fpSite->element(711, 'legacy-jpg', null, 40);
\craft\db\Query::$tables[$syncs][] = ['id' => 95, 'element_id' => 711, 'image_key' => "{$legacy['key']}#replaced-95"];
$result = $fpImages->importFromField($legacy, folderPathOverride: 'contentiq/page/gallery');
check('from the legacy folder into a gallery folder, though the names clash', [710, 40, null], [$result['id'], $folderOf(710), $result['warning']]);
$setPrivate($fpImages, ['_legacyFolderPath' => null]);
$fpImages->setGalleryFolderIds([]);

// Page G's gallery lists a picture page H fetched first; the move fails.
$gallery = $seed($lockedData);
$put($g, 'v1', $after);
$fpSite->element(600, 'a-long-gallery-name-jpg', null, 50);
$fpFolders->paths[50] = 'contentiq/h';
\craft\db\Query::$tables[$syncs][0]['image_key'] = "{$g}#replaced-1";
\craft\db\Query::$tables[$syncs][] = ['id' => 96, 'element_id' => 600, 'image_key' => $g, 'source_sha256' => hash('sha256', 'v1')];
$fpImages->forgetLockedGalleries();
$fpSite->moveFails = true;
$targets = callPrivate($lockedImports, '_preparePageAssetTargets', [$lockedData, callPrivate($lockedImports, '_getConfig'), false]);
callPrivate($lockedImports, '_setGalleryFolders', [$lockedData, $targets]);
$out = callPrivate($lockedImports, '_importPageAssets', [$lockedData, $targets, false]);
check('a failed move into the gallery is in the page’s warnings; the old copy stays', [['“a-long-gallery-name-jpg” couldn’t be moved into this page’s gallery folder.'], [500]], [$out['warnings'], $in($gallery)]);
$fpSite->moveFails = false;

echo "\nA block image that can't be imported is reported\n";

$prevImages = \matrixcreate\contentiqimporter\ContentIQImporter::$plugin->images;
\matrixcreate\contentiqimporter\ContentIQImporter::$plugin->images = new class extends \matrixcreate\contentiqimporter\services\ImageImportService {
    public function importFromField(?array $imageField, bool $dryRun = false, ?string $folderPathOverride = null, ?int $maxBytes = null, bool $keepInPlace = false): ?array { return null; }
};
$builder  = new \matrixcreate\contentiqimporter\services\MatrixBuilder();
$warnings = fn () => (new ReflectionProperty($builder, '_warnings'))->getValue($builder);
$report   = [];
$broken   = ['key' => '1/340/broken.jpg', 'url' => 'http://127.0.0.1/broken.jpg'];
$line     = 'Could not import image "1/340/broken.jpg" — see the Craft log for details.';
callPrivate($builder, '_handleImage', ['image', $broken, &$report, true]);
check('dry run: no warning', [], $warnings());
callPrivate($builder, '_handleImage', ['image', $broken, &$report, false]);
callPrivate($builder, '_handleImage', ['mobileImage', $broken, &$report, false]);
check('a single image field: one warning per file', [$line], $warnings());
callPrivate($builder, '_handleImages', ['images', [$broken, ['url' => 'http://127.0.0.1/b.jpg', 'filename' => 'b.jpg']], &$report, false]);
check('an image list: each file named once', [$line, 'Could not import image "b.jpg" — see the Craft log for details.'], $warnings());
(new ReflectionProperty($builder, '_warnings'))->setValue($builder, []);
callPrivate($builder, '_handleImage', ['videoAsset', $broken, &$report, false, false]);
check('a video or poster keeps its own wording only', [[], 2], [$warnings(), preg_match_all('/_handleImage\(\'(?:videoAsset|alternativePosterImage)\'[^;]*, false\)/', file_get_contents(__DIR__ . '/../src/services/MatrixBuilder.php'))]);
\matrixcreate\contentiqimporter\ContentIQImporter::$plugin->images = $prevImages;

echo "\nReplaced files — a draft’s copy of a gallery locks nothing\n";

$setPrivate($fpImages, ['_volume' => new \craft\models\Volume(1), '_folder' => $pageFolder, '_relocate' => true, '_legacyFolderPath' => null, '_frozenFolderIds' => [], '_diverted' => [], '_ownEntryId' => null]);
$fpImages->setProtectedFolderIds([]);
$fpImages->setGalleryFolderIds([]);
$owner = fn (int $id, array $is = []) => \craft\db\Query::$tables['{{%elements}}'][] = $is + ['id' => $id, 'draftId' => null, 'revisionId' => null, 'dateDeleted' => null];

foreach (['a draft' => ['draftId' => 3], 'a revision' => ['revisionId' => 4], 'a deleted page' => ['dateDeleted' => '2026-12-01']] as $what => $is) {
    $lockedElsewhere(0);
    \craft\elements\Entry::$blocks[] = $galleryBlock('uid-40', 92);
    $owner(92, $is);
    $fpImages->importFromField($shared);
    check("a gallery owned by {$what} locks nothing", 10, $folderOf(700));
}
$lockedElsewhere(0);
\craft\elements\Entry::$blocks[] = $galleryBlock('uid-40', 93);
$fpImages->importFromField($shared);
check('... nor one whose owner is gone', 10, $folderOf(700));
$lockedElsewhere(1);
\craft\elements\Entry::$blocks[] = $galleryBlock('uid-40', 92);
$owner(92, ['draftId' => 3]);
$fpImages->importFromField($shared);
check('... and the live page’s own locked gallery still does', 40, $folderOf(700));

echo "\nReplaced files — diverted, then unlocked\n";

// Page 90's gallery shows folder 10, this page's own folder, which holds the old hero.
$hero = ['key' => '1/340/hero.jpg', 'url' => 'http://127.0.0.1/1/340/hero.jpg', 'filename' => 'hero.jpg'];
$heroShown = function () use ($reset, $put, $fpSite, $fpDb, $fpImages, $fpFolders, $syncs, $galleryBlock, $folderUid, $setPrivate, $hero): void {
    $reset();
    $put($hero['key'], 'v1');
    $fpSite->element(700, 'hero-jpg', null, 10);
    \craft\db\Query::$tables[$syncs][] = ['id' => 60, 'element_id' => 700, 'image_key' => "{$hero['key']}#replaced-60"];
    $fpDb->nextRow = 61;
    \craft\elements\Entry::$blocks = [$galleryBlock($folderUid(10))];
    \craft\db\Query::$tables['{{%contentiq_entry_syncs}}'] = [['element_id' => 90, 'locked' => 1]];
    $fpFolders->paths[10] = 'contentiq/page';
    $setPrivate($fpImages, ['_volume' => new \craft\models\Volume(1), '_folder' => $fpFolders->getFolderById(10), '_relocate' => true, '_legacyFolderPath' => null]);
};
$heroSync = function () use ($fpImages, $hero, $setPrivate): array {
    $fpImages->forgetLockedGalleries();
    $setPrivate($fpImages, ['_diverted' => [], '_filedFolderIds' => [], '_keptFromGalleries' => []]);
    $fpImages->setProtectedFolderIds([]);
    $fpImages->setGalleryFolderIds([]);
    $result = $fpImages->importFromField($hero);

    return [$result, $fpImages->moveReplacedFromProtectedFolders(false)];
};
$whereIs = fn (int $id) => $fpFolders->paths[$folderOf($id)];
$heroShown();
[$result] = $heroSync();
check('locked: the new copy is put aside, the old one stays in the gallery', [500, 'contentiq/page/New files', 'contentiq/page'], [$result['id'], $whereIs(500), $whereIs(700)]);
\craft\db\Query::$tables['{{%contentiq_entry_syncs}}'] = [['element_id' => 90, 'locked' => 0]];
[$result, $warnings] = $heroSync();
check('unlocked: it moves in though the names clash, and the old one leaves for Replaced', ['contentiq/page', 'contentiq/page/Replaced', null, []], [$whereIs(500), $whereIs(700), $result['warning'], $warnings]);
$was = [$whereIs(500), $whereIs(700), \craft\elements\Asset::$store[500]->filename, \craft\elements\Asset::$store[700]->filename];
[$result, $warnings] = $heroSync();
check('... and the next sync moves nothing', [$was, false, null, []], [[$whereIs(500), $whereIs(700), \craft\elements\Asset::$store[500]->filename, \craft\elements\Asset::$store[700]->filename], $result['relocated'], $result['warning'], $warnings]);

$heroShown();
\craft\db\Query::$tables['{{%contentiq_entry_syncs}}'] = [['element_id' => 90, 'locked' => 0]];
$heroSync();
check('downloaded straight into a folder another gallery shows: the old copy leaves it', ['contentiq/page', 'contentiq/page/Replaced'], [$whereIs(500), $whereIs(700)]);
$heroShown();
\craft\elements\Entry::$blocks = [];
$heroSync();
check('... no gallery shows it: the old file keeps its address', 'contentiq/page', $whereIs(700));

// Both copies already in a folder that a gallery on another page shows.
$bothIn = function (array $entrySyncs, bool $replacedShown = false) use ($heroShown, $heroSync, $whereIs, $galleryBlock, $folderUid, $fpFolders): string {
    $heroShown();
    \craft\elements\Entry::$blocks = [];
    $heroSync();
    \craft\db\Query::$tables['{{%elements}}'][] = ['id' => 91, 'draftId' => null, 'revisionId' => null, 'dateDeleted' => null];
    \craft\elements\Entry::$blocks = [$galleryBlock($folderUid(10))];

    if ($replacedShown) {
        $fpFolders->paths[77] = 'contentiq/page/Replaced';
        \craft\elements\Entry::$blocks[] = $galleryBlock($folderUid(77), 91);
    }

    \craft\db\Query::$tables['{{%contentiq_entry_syncs}}'] = $entrySyncs;
    $heroSync();

    return $whereIs(700);
};
check('both copies in a folder a locked page’s gallery shows: the old one stays', 'contentiq/page', $bothIn([['element_id' => 90, 'locked' => 1]]));
check('... but not for a never-synced page’s', 'contentiq/page/Replaced', $bothIn([]));
check('... and leaves once that page is unlocked', 'contentiq/page/Replaced', $bothIn([['element_id' => 90, 'locked' => 0]]));
check('... unless a locked page’s gallery shows the Replaced folder itself', 'contentiq/page', $bothIn(
    [['element_id' => 90, 'locked' => 0], ['element_id' => 91, 'locked' => 1]],
    true,
));

// The same from the legacy flat folder, with no gallery anywhere.
$heroShown();
\craft\elements\Entry::$blocks = [];
$setPrivate($fpImages, ['_legacyFolderPath' => 'contentiq']);
$fpSite->element(701, 'hero-jpg', null, 30);
$result = $fpImages->importFromField($hero);
check('a legacy file joins its own old copy though the names clash', [701, 10, null], [$result['id'], $folderOf(701), $result['warning']]);
$setPrivate($fpImages, ['_legacyFolderPath' => null]);

$lockedElsewhere(0);
$fpSite->moveFails = true;
$result = $fpImages->importFromField($shared);
check('a failed move is said, whichever folder it was for', '“shared.jpg” couldn’t be moved to its folder.', str_replace('-jpg', '.jpg', (string)$result['warning']));
$fpSite->moveFails = false;

$lockedElsewhere(0);
$fpImages->setProtectedFolderIds([40]);
$fpImages->setGalleryFolderIds([50]);
$fpFolders->paths[50] = 'contentiq/other';
$result = $fpImages->importFromField($shared, folderPathOverride: 'contentiq/other');
check('left in this page’s own gallery on purpose: nothing to say', [40, null], [$folderOf(700), $result['warning']]);
$fpImages->setProtectedFolderIds([]);
$fpImages->setGalleryFolderIds([]);

echo "\nReplaced files — galleries unreadable, and the locked row’s lines\n";

$lockedElsewhere(1);
$put($new['key'], 'v0');
\craft\elements\Entry::$blockReadFails = true;
$result = $fpImages->importFromField($new, folderPathOverride: 'contentiq/page/gallery');
check('unreadable: one “New files” level, no deeper', 'contentiq/page/gallery/New files', $fpFolders->paths[$folderOf($result['id'])]);

$lockedElsewhere(1);
$put($new['key'], 'v0');
$fpFolders->paths[60] = 'contentiq/about';
\craft\elements\Entry::$blocks = [$galleryBlock($folderUid(60))];
$out = $lockedSync(['document' => ['path' => ['About']], 'assets' => [$new], 'blocks' => []]);
check('a locked page’s own sync reports a file another locked gallery kept out', $divertedOne, $out['warnings']);

echo "\nReplaced files — the run’s pages reach the batch and the Globals step\n";

$runPlugin = new class extends \matrixcreate\contentiqimporter\ContentIQImporter {
    public object $syncRuns;
    public object $images;
    public object $imports;
    public object $assetRekey;
    public object $globals;
    public object $locks;
};
$runPlugin->syncRuns   = $jobRuns;
$runPlugin->images     = $fpImages;
$runPlugin->assetRekey = $fpService;
$runPlugin->imports    = new class {
    public function beginRun(): void {}
    public function restoreRunState(array $state): void {}
};
$runPlugin->locks = new class {
    public function globalsLocked(): bool { return false; }
    public function relockGlobals($message = null): void {}
};
$prevRunPlugin = \matrixcreate\contentiqimporter\ContentIQImporter::$plugin;
\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = $runPlugin;
$syncedPage = function (int $locked = 1) use ($lockedElsewhere, $setPrivate, $fpImages, $pageFolder, $run, $page90): void {
    $lockedElsewhere($locked);
    \craft\db\Query::$tables[$run] = [$page90];
    $setPrivate($fpImages, ['_volume' => new \craft\models\Volume(1), '_folder' => $pageFolder, '_relocate' => true, '_legacyFolderPath' => null]);
};

$syncedPage();
$batch = (new ReflectionClass(\matrixcreate\contentiqimporter\jobs\ImportPagesJob::class))->newInstanceWithoutConstructor();
$batch->runId = 7;
callPrivate($batch, 'beforeBatch');
$fpImages->importFromField($shared);
check('a later page batch doesn’t treat the run’s pages as locked', 10, $folderOf(700));

$syncedPage();
$runPlugin->globals = new class($fpImages, $shared, $setPrivate, $pageFolder) {
    public function __construct(private object $images, private array $shared, private Closure $setPrivate, private object $folder) {}
    public function checkUrlPrefixDrift(array $collections): array { return []; }

    // As GlobalsImportService does: reset, prepare, import.
    public function import(array $globals, bool $dryRun = false): array
    {
        $this->images->reset();
        ($this->setPrivate)($this->images, ['_volume' => new \craft\models\Volume(1), '_folder' => $this->folder, '_relocate' => true]);
        $this->images->importFromField($this->shared);

        return [];
    }
};
callPrivate(new \matrixcreate\contentiqimporter\jobs\FinaliseRunJob(['runId' => 7]), '_runGlobalsStep', [
    new SyncRun(7, 'api', 'finalising', 'globals', 'pending', [], [], ['x' => 1], null, null, null, 0, 0, null, null),
    $runPlugin,
]);
check('the Globals step keeps the run’s pages through its reset', 10, $folderOf(700));

// A Globals logo whose folder a locked gallery shows.
require_once __DIR__ . '/../src/services/GlobalsImportService.php';
$lockedElsewhere(1);
$put($new['key'], 'v0');
$fpFolders->paths[60] = '';
\craft\elements\Entry::$blocks = [$galleryBlock($folderUid(60))];
$globalsApp = \Craft::$app;
$logoApp = new class($globalsApp) {
    public function __construct(private object $app) {}
    public function getGlobals(): object
    {
        return new class {
            public function getSetByHandle(string $handle): object
            {
                return new class {
                    public function getFieldLayout(): ?\craft\models\FieldLayout { return null; }
                    public function setFieldValues(array $values): void {}
                };
            }
        };
    }
    public function getElements(): object
    {
        return new class($this->app->getElements()) {
            public function __construct(private object $elements) {}
            public function saveElement($element, $validate = true): bool { return !$element instanceof \craft\elements\Asset || $this->elements->saveElement($element); }
        };
    }
    public function __call(string $name, array $args): mixed { return $this->app->$name(...$args); }
};
\Craft::$app = $logoApp;
$report = ['warnings' => [], 'imageCount' => 0, 'imagesReused' => 0, 'globalSets' => []];
callPrivate(new \matrixcreate\contentiqimporter\services\GlobalsImportService(), '_writeCompanyInfo', [['branding' => ['main_logo' => ['url' => 'http://93.184.216.34/' . $new['key']] + $new]], false, &$report]);
\Craft::$app = $globalsApp;
check('a Globals image put elsewhere gets a report line', true, in_array('1 file isn’t in its usual folder because a locked page’s gallery shows that folder.', $report['warnings'], true));
$lockedElsewhere(null);
$put($new['key'], 'v0');
$fpFolders->paths[60] = '';
\craft\elements\Entry::$blocks = [$galleryBlock($folderUid(60))];
\Craft::$app = $logoApp;
$report = ['warnings' => [], 'imageCount' => 0, 'imagesReused' => 0, 'globalSets' => []];
callPrivate(new \matrixcreate\contentiqimporter\services\GlobalsImportService(), '_writeCompanyInfo', [['branding' => ['main_logo' => ['url' => 'http://93.184.216.34/' . $new['key']] + $new]], false, &$report]);
\Craft::$app = $globalsApp;
$saved = array_key_last(\craft\elements\Asset::$store);
check('a Globals image goes to its own folder when only a page with no sync row shows it', ['', false], [$fpFolders->paths[$folderOf($saved)], str_contains(implode(' ', $report['warnings']), 'usual folder')]);
\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = $prevRunPlugin;

echo "\nA field image outside the blocks that can't be imported is reported\n";

$prevImages = \matrixcreate\contentiqimporter\ContentIQImporter::$plugin->images;
\matrixcreate\contentiqimporter\ContentIQImporter::$plugin->images = new class extends \matrixcreate\contentiqimporter\services\ImageImportService {
    public function importFromField(?array $imageField, bool $dryRun = false, ?string $folderPathOverride = null, ?int $maxBytes = null, bool $keepInPlace = false): ?array { return null; }
};
$broken = fn (string $name) => ['key' => $name, 'url' => 'http://127.0.0.1/' . $name];
$lineFor = fn (string $name) => \matrixcreate\contentiqimporter\services\MatrixBuilder::imageFailedWarning($broken($name));
$reported = function (string $method, array $args) use ($lockedImports): array {
    $result = ['warnings' => [], 'images' => []];
    $at     = array_search('RESULT', $args, true);
    $args[$at] = &$result;
    callPrivate($lockedImports, $method, $args);

    return $result['warnings'];
};
check('SEO image', [$lineFor('og')], $reported('_resolveSeoFields', [['og_image' => $broken('og')], [], false, 'RESULT']));
check('card image', [$lineFor('card')], $reported('_resolveCardFields', [['image' => $broken('card')], false, 'RESULT']));
check('... not on a dry run', [], $reported('_resolveCardFields', [['image' => $broken('card')], true, 'RESULT']));
check('hero images', [$lineFor('desk'), $lineFor('mob')], $reported('_buildHeroInnerFields', [['fields' => ['image' => $broken('desk'), 'mobile_image' => $broken('mob')]], false, null, 'RESULT']));
check('hero carousel images, once per file', [$lineFor('one')], $reported('_importHeroCarouselImages', [[$broken('one'), $broken('one')], false, 'RESULT']));
$prevNodes = \matrixcreate\contentiqimporter\ContentIQImporter::$plugin->nodes ?? null;
\matrixcreate\contentiqimporter\ContentIQImporter::$plugin->nodes = new \matrixcreate\contentiqimporter\services\NodesRenderer();
check('Call to Action images', [$lineFor('cta'), $lineFor('bg')], $reported('_buildCtaContentValues', [['fields' => ['image' => $broken('cta'), 'background_image' => $broken('bg')]], false, 'RESULT']));
\matrixcreate\contentiqimporter\ContentIQImporter::$plugin->nodes  = $prevNodes;
\matrixcreate\contentiqimporter\ContentIQImporter::$plugin->images = $prevImages;

echo "\nReplaced files — where the move runs\n";

$move = "ContentIQImporter::\$plugin->images->moveReplacedFromProtectedFolders(\$dryRun)";
$importSource = file_get_contents(__DIR__ . '/../src/services/ImportService.php');
check('wiring: the gallery folders are named before the files are filed, on both written paths', 2, preg_match_all('/_setGalleryFolders\(\$data, \$assetTargets\);\s*\$\w+\s*=\s*\$this->_importPageAssets\(/', $importSource));
check('wiring: every written page path (normal, child, Call to Action) keeps the move warnings for the sidebar', 3, preg_match_all('/\$result\[\'galleryWarnings\'\] = ContentIQImporter::\$plugin->images->moveReplacedFromProtectedFolders\(\$dryRun\);\s*\$result\[\'warnings\'\]\s*= array_merge\(\$result\[\'warnings\'\], \$result\[\'galleryWarnings\'\]\);/', $importSource));
check('wiring: once per written page path (normal, collection child, Call to Action), and never on a locked one', 3, substr_count($importSource, 'moveReplacedFromProtectedFolders('));
check('wiring: importPage() moves after its blocks, hero, card, SEO and CTA images', true, $inOrder('services/ImportService.php', ['public function importPage(', 'setProtectedFolderIds(', 'matrixBuilder->build(', '_resolveSeoFields(', '_resolveCardFields(', '_buildHeroField(', '_resolveCtaBlocks($dryMatrix', '$footerGlobalCtaIntent = $this->_resolveCtaBlocks(', $move, '$fieldValues = array_merge(']));
check('wiring: a collection child moves after its blocks and SEO image', true, $inOrder('services/ImportService.php', ['private function _importCollectionChild(', 'setProtectedFolderIds(', '_buildBlockFieldValues(', '_resolveSeoFields(', $move, 'findExistingEntry(']));
check('wiring: the locked path freezes its galleries before its files are filed', true, $inOrder('services/ImportService.php', ['public function importPageAssetsOnly(', '_ensurePageFolders(', '_shownGalleryFolderIds(', '$images->setFrozenFolderIds(', '_importPageAssets(']));
check('wiring: the job and the console hand over the locked entry', [true, true], [
    $inOrder('jobs/ImportPagesJob.php', ['importPageAssetsOnly($payload, entry: $existingEntry)']),
    $inOrder('console/controllers/ImportController.php', ['importPageAssetsOnly($data, $this->dryRun, $existingEntry)']),
]);
check('wiring: every run, batch and Unsorted pass reads the locked galleries afresh', [true, true, true, true], [
    $inOrder('jobs/ImportPagesJob.php', ['function beforeBatch(', 'images->forgetLockedGalleries(']),
    $inOrder('jobs/UnsortedFilesJob.php', ['function _run(', 'images->forgetLockedGalleries(']),
    $inOrder('controllers/CpController.php', ['imports->beginRun();', 'images->forgetLockedGalleries(']),
    $inOrder('console/controllers/ImportController.php', ['beginRun();', 'images->forgetLockedGalleries(']),
]);

echo "\nThe sidebar shows the run’s warnings\n";

$guard = \matrixcreate\contentiqimporter\helpers\WidgetSyncGuard::class;
$failed = 'Could not import image "1/340/a.jpg" — see the Craft log for details.';
check('sidebar: every warning once, then ContentiQ’s notes', "{$failed}\n\nSecond.\n\nPage\nA note", $guard::shownNotes([$failed, 'Second.', $failed], "Page\nA note"));
check('sidebar: no warnings leaves the notes alone, and nothing is nothing', ['A note', ''], [$guard::shownNotes([], 'A note'), $guard::shownNotes([], '')]);

echo "\nOne file that fails is one line\n";

$builder  = new \matrixcreate\contentiqimporter\services\MatrixBuilder();
$item     = fn (string $key, string $name = 'x.jpg') => ['key' => $key, 'url' => 'http://127.0.0.1/' . $key, 'filename' => $name];
// A page whose own list, SEO image, card and block all want the same files, none of which downloads.
$failing = function (array $files) use ($reset, $lockedImports, $builder, $item, $fpImages): array {
    $reset();
    $fpImages->forgetFailureReports();
    $data    = ['document' => ['path' => ['page']], 'assets' => $files, 'linked_assets' => array_map(fn ($f) => $f + ['mime' => 'image/jpeg'], $files), 'blocks' => []];
    $targets = callPrivate($lockedImports, '_preparePageAssetTargets', [$data, callPrivate($lockedImports, '_getConfig'), false]);
    $result  = ['warnings' => callPrivate($lockedImports, '_importPageAssets', [$data, $targets, false])['warnings'], 'images' => []];
    (new ReflectionProperty($builder, '_warnings'))->setValue($builder, []);

    foreach ($files as $file) {
        callPrivate($lockedImports, '_resolveSeoFields', [['og_image' => $file], [], false, &$result]);
        callPrivate($lockedImports, '_resolveCardFields', [['image' => $file], false, &$result]);
        $report = [];
        callPrivate($builder, '_handleImage', ['image', $file, &$report, false]);
        callPrivate($builder, '_handleImages', ['images', [$file], &$report, false]);
    }

    return array_merge($result['warnings'], (new ReflectionProperty($builder, '_warnings'))->getValue($builder));
};
$listLine = 'Could not import page asset "1/340/gone.jpg" — see the Craft log for details.';
check('in the page’s list, its links, SEO, card and a block: one line', [$listLine], $failing([$item('1/340/gone.jpg')]));
check('two files of one name: two lines', [$listLine, str_replace('1/340', '1/341', $listLine)], $failing([$item('1/340/gone.jpg'), $item('1/341/gone.jpg')]));
check('the next page says it again', [$listLine], $failing([$item('1/340/gone.jpg')]));
$fieldsOnly = function (array $files) use ($reset, $lockedImports): array {
    $reset();
    callPrivate($lockedImports, '_preparePageAssetTargets', [['document' => ['path' => ['page']]], callPrivate($lockedImports, '_getConfig'), false]);
    $result = ['warnings' => [], 'images' => []];

    foreach ($files as $file) {
        callPrivate($lockedImports, '_resolveSeoFields', [['og_image' => $file], [], false, &$result]);
    }

    return $result['warnings'];
};
check('without keys, two urls with one filename are two lines', 2, count($fieldsOnly([['url' => 'http://127.0.0.1/a/x.jpg', 'filename' => 'x.jpg'], ['url' => 'http://127.0.0.1/b/x.jpg', 'filename' => 'x.jpg']])));

echo "\nA locked page’s chosen gallery images are counted\n";

$chosenBlock = fn (array $images, string $source = 'images') => ['type' => 'image_gallery', 'fields' => ['source' => $source, 'images' => $images]];
$one   = $item('1/340/one.jpg', 'one.jpg');
$two   = $item('1/340/two.jpg', 'two.jpg');
$heldTwo = '2 files weren’t added because this page is locked. Unlock it and sync to add them.';
// The gallery showed a folder in Craft; ContentiQ now picks its images.
$gallery  = $seed($lockedData);
$switched = ['blocks' => [$chosenBlock([$one, $two]), $chosenBlock([$one])], 'assets' => []] + $lockedData;
$shownBlock = [$galleryBlock($folderUid($gallery))];
$put($one['key'], '1');
$put($two['key'], '2');
$fpDb->writes = [];
$saved = $fpSite->saved;
$first = $lockedSync($switched, $shownBlock);
$again = $lockedSync($switched, $shownBlock);
check('folder gallery switched to picked images: each new file counted once, and again next sync', [[$heldTwo], [$heldTwo]], [$first['warnings'], $again['warnings']]);
check('... and nothing is downloaded, filed or written', [$saved, [500], []], [$fpSite->saved, $in($gallery), $fpDb->writes]);
check('... a dry run says the same', [$heldTwo], $lockedSync($switched, $shownBlock, true)['warnings']);

// Picked images Craft already has: by key, and by name with no row.
$fpSite->element(720, 'one-jpg', null, 40);
\craft\db\Query::$tables[$syncs][] = ['id' => 97, 'element_id' => 720, 'image_key' => $one['key']];
$fpSite->element(721, 'two-jpg', null, $fpImages->resolveFolderByPath('contentiq/about', false)->id);
$quiet = [$lockedSync($switched, $shownBlock)['warnings'], $lockedSync($switched, $shownBlock)['warnings']];
check('nothing new: quiet, twice', [[], []], $quiet);
check('a folder gallery’s images field counts nothing', [], $lockedSync(['blocks' => [$chosenBlock([$item('1/340/three.jpg', 'three.jpg')], 'folder')], 'assets' => []] + $lockedData)['warnings']);
$gallery = $seed($lockedData);
$put($g, 'v1', $after);
check('a picture both picked and in the page’s list is counted once', [$heldOne], $lockedSync(['blocks' => array_merge($lockedData['blocks'], [$chosenBlock([$lockedData['assets'][0]])])] + $lockedData)['warnings']);

echo "\nOnly locked pages hold a folder\n";

$fresh = function () use ($setPrivate, $fpImages, $pageFolder): void {
    $setPrivate($fpImages, ['_volume' => new \craft\models\Volume(1), '_folder' => $pageFolder, '_relocate' => true, '_legacyFolderPath' => null, '_frozenFolderIds' => [], '_keptFromGalleries' => [], '_diverted' => [], '_ownEntryId' => null, '_pageTitles' => [], '_allowPrivateAssetUrls' => true, '_privateUrlBypassLogged' => true]);
    $fpImages->setProtectedFolderIds([]);
    $fpImages->setGalleryFolderIds([]);
};
$fresh();
// A copy of a synced page, made by hand: the same gallery folder, no sync row.
$gallery = $seed($lockedData);
\craft\elements\Entry::$blocks = [$galleryBlock($folderUid($gallery), 92)];
\craft\db\Query::$tables['{{%elements}}'][] = ['id' => 92, 'draftId' => null, 'revisionId' => null, 'dateDeleted' => null];
$put($g, 'v1', $after);
$unlockedSync($lockedData);
check('a duplicate with no sync row doesn’t freeze the original’s gallery', [[501], $fpFolders->paths[$gallery] . '/Replaced'], [$in($gallery), $fpFolders->paths[$folderOf(500)] ?? null]);

echo "\nMatched pages with no sync row are locked for the run\n";

$fresh();
$reset();
\craft\elements\Entry::make(90, 'pages', 'rowless');
\craft\elements\Entry::make(91, 'pages', 'unlocked');
\craft\elements\Entry::make(94, 'pages', 'mapped');
\craft\db\Query::$tables['{{%contentiq_entry_syncs}}'] = [['element_id' => 91, 'locked' => 0, 'contentiq_page_id' => null], ['element_id' => 94, 'locked' => 1, 'contentiq_page_id' => 4]];
$payload = fn (string $slug, int $id) => ['document' => ['slug' => $slug, 'id' => $id]];
$pages = [$payload('unlocked', 2), $payload('rowless', 1), $payload('new', 3), $payload('mapped', 4), null];
check('only the matched page with no row, in either order', [[90], [90]], [$lockedImports->unsyncedMatchedEntryIds($pages), $lockedImports->unsyncedMatchedEntryIds(array_reverse($pages))]);

foreach ([90, 91, 94] as $id) {
    unset(\craft\elements\Entry::$store[$id]);
}

$lockedElsewhere(null);
$fpImages->forgetLockedGalleries([], [90]);
$fpImages->importFromField($shared);
check('held: another page’s sync leaves the file in its gallery', 40, $folderOf(700));
$lockedElsewhere(null);
$jobRuns->state = ['heldEntryIds' => [90]];
\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = $runPlugin;
\craft\db\Query::$tables[$run] = [];
callPrivate($batch, 'beforeBatch');
$fpImages->importFromField($shared);
check('... from a page batch that never reached the held page', 40, $folderOf(700));
$runPlugin->globals->import([]);
check('... and through the Globals step’s reset', 40, $folderOf(700));
$lockedElsewhere(null);
\craft\db\Query::$tables[$syncs][0]['image_key'] = $library;
\craft\db\Query::$tables[$run] = [];
$jobRuns->step  = 'unsorted';
$jobRuns->state = ['heldEntryIds' => [90]];
$jobRunImports->result = null;
$jobApi->pages = [$ok([['id' => 1, 'key' => $library, 'url' => 'http://127.0.0.1/' . $library, 'filename' => 'team.jpg']], null)];
$fpApp       = \Craft::$app;
\Craft::$app = new class($fpApp) {
    public object $config;
    public function __construct(private object $app)
    {
        $this->config = new class {
            public function getConfigFromFile(string $name): array { return []; }
        };
    }
    public function __call(string $name, array $args): mixed { return $this->app->$name(...$args); }
};
callPrivate(new UnsortedFilesJob(['runId' => 7]), '_run', [(object)['api' => $jobApi, 'imports' => $jobRunImports, 'images' => $fpImages, 'syncRuns' => $jobRuns], $jobRuns]);
\Craft::$app = $fpApp;
\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = $prevRunPlugin;
check('... and from the Unsorted pass, which says why', [40, true], [$folderOf(700), str_contains((string)($jobRunImports->result['warning'] ?? ''), 'a locked page’s gallery shows it')]);
check('wiring: resolved once the lock state is applied, before any page is filed', true, $inOrder('jobs/StageRunJob.php', ['applyLockState(', 'unsyncedMatchedEntryIds(', "'heldEntryIds'", 'new ImportPagesJob(']));
check('wiring: the Globals step and the console import are given the held pages', [true, true], [
    $inOrder('jobs/FinaliseRunJob.php', ["forgetLockedGalleries(\$plugin->syncRuns->syncedEntryIds(\$this->runId), \$run->state['heldEntryIds'] ?? [])"]),
    $inOrder('console/controllers/ImportController.php', ['forgetLockedGalleries([], $this->_heldEntryIds($data, $importService))', '_runBatch(']),
]);

echo "\nThe locked page is named\n";

// Pages 90, 91… each show folder 40, locked; the picture wants to move out of it into this page's gallery.
$named = function (array $titles, array $rowless = []) use ($lockedElsewhere, $fresh, $fpImages, $fpFolders, $galleryBlock, $folderUid, $shared): array {
    $fresh();
    $lockedElsewhere(null);
    \craft\elements\Entry::$blocks = [];
    [\craft\elements\Entry::$titleReads, $rows, $id] = [0, [], 90];

    foreach (array_merge($titles, $rowless) as $i => $title) {
        \craft\elements\Entry::$blocks[] = $galleryBlock($folderUid(40), $id);
        \craft\db\Query::$tables['{{%elements}}'][] = ['id' => $id, 'draftId' => null, 'revisionId' => null, 'dateDeleted' => null];
        \craft\elements\Entry::make($id, 'pages', "p{$id}")->title = $title;

        if ($i < count($titles)) {
            $rows[] = ['element_id' => $id, 'locked' => 1];
        }

        $id++;
    }

    \craft\db\Query::$tables['{{%contentiq_entry_syncs}}'] = $rows;
    $fpFolders->paths[50] = 'contentiq/other';
    $fpImages->setGalleryFolderIds([50]);
    $fpImages->importFromField($shared, folderPathOverride: 'contentiq/other');
    $warnings = $fpImages->folderWarnings();

    foreach (range(90, $id - 1) as $made) {
        unset(\craft\elements\Entry::$store[$made]);
    }

    return $warnings;
};
$line = fn (string $who, string $unlock = 'Unlock that page') => ["1 image isn’t in this page’s gallery because {$who}. {$unlock}, then sync this one again."];
check('one page', $line('a gallery on the locked page “About” shows it'), $named(['About']));
check('two pages', $line('galleries on the locked pages “About” and “Team” show it', 'Unlock those pages'), $named(['About', 'Team']));
check('three or more', $line('galleries on the locked pages “About” and 2 others show it', 'Unlock those pages'), $named(['About', 'Team', 'Jobs']));
check('a page with no sync row is not named', $line('a gallery on the locked page “About” shows it'), $named(['About'], ['Copy of About']));
check('a title is passed as typed, for the screens to escape', $line('a gallery on the locked page “<b>"A" & “B”</b>” shows it'), $named(['<b>"A" & “B”</b>']));
check('an empty title', $line('a gallery on the locked page “Untitled” shows it'), $named(['']));
\craft\elements\Entry::$titleReadFails = true;
check('titles unreadable: the unnamed wording', $line('a locked page’s gallery shows it'), $named(['About']));
check('... and its plural', $line('locked pages’ galleries show it', 'Unlock those pages'), $named(['About', 'Team']));
\craft\elements\Entry::$titleReadFails = false;

$fresh();
$lockedElsewhere(1);
\craft\elements\Entry::make(90, 'pages', 'about')->title = 'About';
\craft\elements\Entry::$titleReads = 0;
$fpImages->importFromField($shared);
$fpImages->folderWarnings();
check('no message, no title query', [40, 0], [$folderOf(700), \craft\elements\Entry::$titleReads]);
$library = '1/_library/team.jpg';
\craft\db\Query::$tables[$syncs][0]['image_key'] = $library;
$item    = ['key' => $library, 'url' => 'http://127.0.0.1/' . $library, 'filename' => 'team.jpg'];
$first   = $fpImages->importUnfiled($item, true)['warning'];
$fpImages->importUnfiled($item, true);
check('a move that stays put names the page, read once', ['“team-jpg” wasn’t moved because a gallery on the locked page “About” shows it. Unlock that page, then sync with “Also import Unsorted files” ticked.', 1], [$first, \craft\elements\Entry::$titleReads]);
$fresh();
$lockedElsewhere(1);
$put($new['key'], 'v0');
\craft\elements\Entry::$blocks = [$galleryBlock($folderUid(40))];
$setPrivate($fpImages, ['_folder' => $fpFolders->getFolderById(40)]);
$fpImages->importUnfiled(['key' => '1/_library/held.jpg', 'url' => 'http://127.0.0.1/' . $new['key'], 'filename' => 'held.jpg'], true);
check('a held download names the page', 'A gallery on the locked page “About” shows its folder. Unlock that page, then sync with “Also import Unsorted files” ticked.', $fpImages->getLastError());
$fpImages->importFromField($new, folderPathOverride: 'contentiq/page/gallery');
check('a file put elsewhere names the page', ['1 file isn’t in its usual folder because a gallery on the locked page “About” shows that folder. Unlock that page, then sync this one again.'], $fpImages->folderWarnings());
$fresh();
$lockedElsewhere(1);
$fpSite->element(701, 'old-jpg', null, 40);
\craft\db\Query::$tables[$syncs][] = ['id' => 90, 'element_id' => 701, 'image_key' => "{$s}#replaced-90"];
$fpImages->setProtectedFolderIds([40]);
check('an old copy that stays names the page', ['An old file stayed in this page’s gallery folder because a gallery on the locked page “About” shows that folder too. Unlock that page, then sync this one again.'], $fpImages->moveReplacedFromProtectedFolders(false));
$fpImages->setProtectedFolderIds([]);
unset(\craft\elements\Entry::$store[90]);
$screens = file_get_contents(__DIR__ . '/../src/templates/_cp/result.twig') . file_get_contents(__DIR__ . '/../src/templates/_cp/sync-result.twig');
check('wiring: neither report prints a warning raw, and the sidebar escapes its notes', [0, true], [preg_match('/(warning|failure|note)\w*\s*\|\s*raw/i', $screens), str_contains(file_get_contents(__DIR__ . '/../src/ContentIQImporter.php'), "data.notes.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;')")]);

echo "\nEvery page says its own failures\n";

$prevPagePlugin = \matrixcreate\contentiqimporter\ContentIQImporter::$plugin;
$prevPageApp    = \Craft::$app;
$deaf = new class extends \matrixcreate\contentiqimporter\services\ImageImportService {
    public function prepare(string $volumeHandle, string $folderPath, bool $dryRun = false, bool $relocate = false, ?string $legacyFolderPath = null): void {}
    public function importFromField(?array $imageField, bool $dryRun = false, ?string $folderPathOverride = null, ?int $maxBytes = null, bool $keepInPlace = false): ?array { return null; }
};
$pagePlugin = new class {
    public object $nodes;
    public object $images;
    public object $imports;
    public object $matrixBuilder;
};
$pagePlugin->nodes         = $sharedPlugin->nodes;
$pagePlugin->images        = $deaf;
$pagePlugin->imports       = $fakePlugin->imports;
$pagePlugin->matrixBuilder = new \matrixcreate\contentiqimporter\services\MatrixBuilder();
\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = $pagePlugin;
$gone     = ['key' => '1/9/gone.jpg', 'url' => 'http://127.0.0.1/gone.jpg'];
$goneLine = \matrixcreate\contentiqimporter\services\MatrixBuilder::imageFailedWarning($gone);
$ctaGone  = sharedCase($sharedContract, 0);
$ctaGone['blocks'][0]['fields']['image'] = $gone;
$says = fn (array $result) => count(array_filter($result['warnings'], fn ($w) => str_contains($w, '1/9/gone.jpg')));
$svc  = newSharedService();
check('two Call to Action pages with the same failing image: a line each', [1, 1], [$says($svc->importPage($ctaGone)), $says($svc->importPage($ctaGone))]);

\Craft::$app = new class($prevPageApp) {
    public object $entries;
    public function __construct(private object $app)
    {
        $this->entries = new class {
            public function getSectionByHandle(string $handle): object { return (object)['id' => 1, 'handle' => $handle]; }
            public function getEntryTypeByHandle(string $handle): object
            {
                return new class {
                    public int $id = 1;
                    public function getFieldLayout(): ?\craft\models\FieldLayout { return null; }
                };
            }
        };
    }
    public function __call(string $name, array $args): mixed { return $this->app->$name(...$args); }
};
$ordinary = ['document' => ['slug' => 'plain', 'title' => 'Plain', 'path' => ['Plain']], 'assets' => [$gone], 'blocks' => []];
$first    = $svc->importPage($ordinary, true);
check('an ordinary page, then a Call to Action page with the same failing image: a line each', [1, 1], [$says($first), $says($svc->importPage($ctaGone))]);
check('... and two locked pages', [1, 1], [$says($svc->importPageAssetsOnly($ordinary)), $says($svc->importPageAssetsOnly($ordinary))]);
$deaf->forgetFailureReports();
check('an empty key is no key: two urls are two files', [true, true, false], [$deaf->claimFailureReport(['key' => '', 'url' => 'a']), $deaf->claimFailureReport(['key' => '', 'url' => 'b']), $deaf->claimFailureReport(['key' => '', 'url' => 'a'])]);
check('... with neither, the line is never hidden', [true, true], [$deaf->claimFailureReport(['key' => '']), $deaf->claimFailureReport(['key' => ''])]);
\Craft::$app = $prevPageApp;
\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = $prevPagePlugin;

$reset();
$keyless = fn (string $n) => ['key' => '', 'url' => "http://127.0.0.1/{$n}.jpg", 'filename' => "{$n}.jpg"];
check('locked page: picked images with empty keys are each counted', 2, $lockedSync(['blocks' => [$chosenBlock([$keyless('k1'), $keyless('k2')])], 'assets' => []] + $lockedData)['held']);

echo "\nA locked gallery on the Replaced folder is said\n";

$fresh();
$lockedElsewhere(0);
$fpSite->element(701, 'old-jpg', null, 40);
\craft\db\Query::$tables[$syncs][] = ['id' => 90, 'element_id' => 701, 'image_key' => "{$s}#replaced-90"];
$fpFolders->paths[77] = 'contentiq/page/gallery/Replaced';
\craft\elements\Entry::$blocks[] = $galleryBlock($folderUid(77), 91);
\craft\db\Query::$tables['{{%elements}}'][] = ['id' => 91, 'draftId' => null, 'revisionId' => null, 'dateDeleted' => null];
\craft\db\Query::$tables['{{%contentiq_entry_syncs}}'][] = ['element_id' => 91, 'locked' => 1];
$fpImages->setProtectedFolderIds([40]);
check('the old file stays, and the report says so', [['An old file stayed in this page’s gallery folder because a locked page’s gallery shows its Replaced folder. Unlock that page, then sync this one again.'], 40], [$fpImages->moveReplacedFromProtectedFolders(false), $folderOf(701)]);
\craft\elements\Entry::make(91, 'pages', 'about')->title = 'About';
$fpImages->forgetLockedGalleries();
check('... naming the page', ['An old file stayed in this page’s gallery folder because a gallery on the locked page “About” shows its Replaced folder. Unlock that page, then sync this one again.'], $fpImages->moveReplacedFromProtectedFolders(false));

// Another page's gallery (90's, unlocked) shows folder 40, and this page filed into it.
$fpImages->setProtectedFolderIds([]);
$setPrivate($fpImages, ['_filedFolderIds' => [40 => true]]);
$another = 'An old file stayed in another page’s gallery folder because a gallery on the locked page “About” shows its Replaced folder. Unlock that page, then sync this one again.';
check('a folder only another page’s gallery shows: said so', [$another], $fpImages->moveReplacedFromProtectedFolders(false));
// Both at once: this page's own gallery folder 50 as well.
$fpFolders->paths[50] = 'contentiq/other';
$fpFolders->paths[78] = 'contentiq/other/Replaced';
$fpSite->element(702, 'mine-jpg', null, 50);
$fpSite->element(703, 'mine-old-jpg', null, 50);
\craft\db\Query::$tables[$syncs][] = ['id' => 91, 'element_id' => 702, 'image_key' => '1/340/mine.jpg'];
\craft\db\Query::$tables[$syncs][] = ['id' => 92, 'element_id' => 703, 'image_key' => '1/340/mine.jpg#replaced-92'];
\craft\elements\Entry::$blocks[] = $galleryBlock($folderUid(78), 91);
$fpImages->forgetLockedGalleries();
$fpImages->setProtectedFolderIds([50]);
$setPrivate($fpImages, ['_filedFolderIds' => [40 => true]]);
check('this page’s and another’s are kept apart', [str_replace('another page’s', 'this page’s', $another), $another], $fpImages->moveReplacedFromProtectedFolders(false));
unset(\craft\elements\Entry::$store[91]);
$setPrivate($fpImages, ['_filedFolderIds' => []]);
$fpImages->setProtectedFolderIds([]);

echo "\nA malformed page doesn’t stop the run\n";

$reset();
\craft\elements\Entry::make(90, 'pages', 'rowless');
$broken = ['document' => ['slug' => 'broken', 'id' => 8, 'content_type' => ['not', 'text']]];
$good   = ['document' => ['slug' => 'rowless', 'id' => 1]];
check('the others are still matched', [90], $lockedImports->unsyncedMatchedEntryIds([$broken, $good]));

echo "\nStaging saves the held pages; --force holds none\n";

$stageRuns = new class extends \matrixcreate\contentiqimporter\services\SyncRunService {
    public array $state = [];
    public array $failed = [];
    public function loadRun(int $id): SyncRun { return new SyncRun($id, 'api', 'staging', null, 'pending', [], [], null, null, null, null, 0, 0, null, null); }
    public function olderActiveRun(int $excludeRunId): ?SyncRun { return null; }
    public function stageRun(int $runId, array $plan): void {}
    public function setState(int $runId, array $state): void { $this->state = $state; }
    public function advance(int $runId, string $phase, ?string $step = null): void {}
    public function setQueueJobId(int $runId, ?int $queueJobId): void {}
    public function fail(int $runId, string $error): void { $this->failed[] = $error; }
};
$stagePlugin = new class extends \matrixcreate\contentiqimporter\ContentIQImporter {
    public object $syncRuns;
    public object $images;
    public object $imports;
    public object $assetRekey;
    public object $locks;
    public object $api;
    public object $planner;
};
foreach ([
    'syncRuns'   => $stageRuns,
    'imports'    => $lockedImports,
    'images'     => $fpImages,
    'locks'      => new class {
        public function applyLockState(?array $ids): void {}
        public function setGlobalsLock(bool $locked): void {}
        public function relockGlobals($m = null): void {}
    },
    'api'        => new class { public function fetchExport(): array { return ['success' => true, 'data' => []]; } },
    'assetRekey' => new class {
        public function run(bool $dryRun): ?string { return null; }
        public function setAsideReplaced(bool $dryRun): ?string { return null; }
    },
    'planner'    => new class($good) {
        public function __construct(private array $good) {}
        public function plan(array $data): array { return ['pages' => [['payload' => $this->good], ['payload' => null]], 'state' => []]; }
    },
] as $name => $double) {
    $stagePlugin->$name = $double;
}
$stageApp = \Craft::$app;
\Craft::$app = new class($stageApp) {
    public object $config;
    public object $entries;
    public function __construct(private object $app)
    {
        $this->config  = new class { public function getConfigFromFile(string $name): array { return []; } };
        $this->entries = new class { public function getSectionByHandle(string $handle): ?object { return null; } };
    }
    public function getMutex(): object
    {
        return new class {
            public function acquire($name, $timeout = 0): bool { return true; }
            public function release($name): void {}
        };
    }
    public function __call(string $name, array $args): mixed { return $this->app->$name(...$args); }
};
\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = $stagePlugin;
(new \matrixcreate\contentiqimporter\jobs\StageRunJob(['runId' => 7]))->execute(null);
\Craft::$app = $stageApp;
\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = $prevPagePlugin;
check('the staged run carries the matched pages with no row', [[], [90]], [$stageRuns->failed, $stageRuns->state['heldEntryIds'] ?? null]);
\craft\helpers\Queue::$pushed = [];

require_once __DIR__ . '/../src/console/controllers/ImportController.php';
$console = (new ReflectionClass(\matrixcreate\contentiqimporter\console\controllers\ImportController::class))->newInstanceWithoutConstructor();
$heldBy  = function (bool $force, array $data) use ($console, $lockedImports): array {
    $console->force = $force;

    return callPrivate($console, '_heldEntryIds', [$data, $lockedImports]);
};
check('console: a batch and a single page hold the matched page; --force holds none', [[90], [90], []], [$heldBy(false, ['pages' => [$good]]), $heldBy(false, $good), $heldBy(true, ['pages' => [$good]])]);
unset(\craft\elements\Entry::$store[90]);

echo "\nOne title query for an Unsorted pass\n";

$fresh();
$lockedElsewhere(1);
\craft\elements\Entry::make(90, 'pages', 'about')->title = 'About';
$fpFolders->paths[40] = 'contentiq/page/gallery';
$fpSite->element(701, 'two-jpg', null, 40);
\craft\db\Query::$tables[$syncs] = [['id' => 1, 'element_id' => 700, 'image_key' => '1/_library/a.jpg'], ['id' => 2, 'element_id' => 701, 'image_key' => '1/_library/b.jpg']];
\craft\elements\Entry::$titleReads = 0;
$fpImages->forgetLockedGalleries();
$unfiledWarnings = array_map(fn (string $n) => $lockedImports->importUnsortedFile(['key' => "1/_library/{$n}.jpg", 'url' => "http://127.0.0.1/{$n}.jpg", 'filename' => "{$n}.jpg", 'mime' => 'image/jpeg'])['warning'], ['a', 'b']);
check('two blocked files, both named, one title query', [2, 1], [count(array_filter($unfiledWarnings, fn ($w) => str_contains((string)$w, '“About”'))), \craft\elements\Entry::$titleReads]);
unset(\craft\elements\Entry::$store[90]);

echo "\nAn image that isn’t moving costs no folder read\n";

$fresh();
$lockedElsewhere(0);
\craft\db\Query::$joins = 0;
$result = $fpImages->importFromField($shared, folderPathOverride: 'contentiq/page/gallery');
check('already in its folder: reused, nothing read', [700, 0], [$result['id'], \craft\db\Query::$joins]);

echo "\nA Call to Action page prepares its own images\n";

$ctaPlugin = (object)['api' => $ciq, 'assetRekey' => $fpService, 'nodes' => $sharedPlugin->nodes, 'imports' => $fakePlugin->imports, 'images' => null];
$prevCtaPlugin = \matrixcreate\contentiqimporter\ContentIQImporter::$plugin;
\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = $ctaPlugin;
$picture = ['key' => '1/9/cta.jpg', 'url' => 'http://127.0.0.1/1/9/cta.jpg', 'filename' => 'cta.jpg'];
$ctaPage = sharedCase($sharedContract, 0);
$ctaPage['blocks'][0]['fields']['image'] = $picture;
check('the export sends no path for one', null, $ctaPage['document']['path']);
// A worker that has prepared nothing.
$worker = function () use ($ctaPlugin, $setPrivate): void {
    $ctaPlugin->images = new ImageImportService();
    $setPrivate($ctaPlugin->images, ['_privateUrlBypassLogged' => true]);
};
$ctaSync = function (?array $page = null, bool $dryRun = false) use ($ctaPage): array {
    $svc = newSharedService();
    (new ReflectionProperty(ImportService::class, '_config'))->setValue($svc, ['assetFolderStrategy' => 'sitemap', 'allowPrivateAssetUrls' => true]);
    $result = $svc->importPage($page ?? $ctaPage, $dryRun);

    return [$svc->saves[0]['values'] ?? [], $result, count($svc->saves)];
};

$reset();
$put($picture['key'], 'v0');
$worker();
[$values, $result] = $ctaSync();
check('first page of a fresh worker: the image is imported, into the base folder', [[500], 30, []], [$values['image'] ?? null, $folderOf(500), $result['warnings']]);
$worker();
[$values] = $ctaSync();
check('... and an entry that has it keeps it', [[500], 1], [$values['image'] ?? null, $fpSite->saved]);
check('no background in the payload: cleared, as before', [], $values['desktopBackgroundImage'] ?? null);

$reset();
$put($picture['key'], 'v0');
$worker();
$ctaPlugin->images->prepare('images', 'contentiq/page', relocate: true);
$ctaSync();
check('its folder is its own, whatever page came before', 30, $folderOf(500));

$reset();
$worker();
$fpSite->downloadFails = true;
[$values, $result] = $ctaSync();
check('a failed download leaves the field alone, and says so', [false, [\matrixcreate\contentiqimporter\services\MatrixBuilder::imageFailedWarning($picture)]], [array_key_exists('image', $values), $result['warnings']]);
$noUrl = $ctaPage;
$noUrl['blocks'][0]['fields']['image'] = ['key' => $picture['key']];
[$values, $result] = $ctaSync($noUrl);
check('... so does an image with no address', [false, 1], [array_key_exists('image', $values), count($result['warnings'])]);
$none = $ctaPage;
$none['blocks'][0]['fields']['image'] = null;
[$values] = $ctaSync($none);
check('no image in the payload: cleared', [], $values['image'] ?? null);

$reset();
$put($picture['key'], 'v0');
$fpFolders->paths = [10 => 'contentiq/page'];
$worker();
[, , $saves] = $ctaSync(dryRun: true);
check('a dry run creates nothing', [[10 => 'contentiq/page'], 0, 0, []], [$fpFolders->paths, $fpSite->saved, $saves, \craft\elements\Asset::$store]);

// Filed in another page's folder by an earlier run.
$filedIn = function (int $folder) use ($reset, $put, $fpSite, $syncs, $picture): void {
    $reset();
    $put($picture['key'], 'v0');
    $fpSite->element(700, 'cta-jpg', null, $folder);
    \craft\db\Query::$tables[$syncs][] = ['id' => 70, 'element_id' => 700, 'image_key' => $picture['key']];
};
$filedIn(10);
$worker();
[$values] = $ctaSync();
check('filed in another page’s folder: used where it is, under sitemap too', [[700], 10], [$values['image'] ?? null, $folderOf(700)]);
$filedIn(40);
\craft\elements\Entry::$blocks = [$galleryBlock($folderUid(40))];
\craft\db\Query::$tables['{{%contentiq_entry_syncs}}'] = [['element_id' => 90, 'locked' => 1]];
$worker();
[$values] = $ctaSync();
check('... and so is one in a locked page’s gallery', [[700], 40], [$values['image'] ?? null, $folderOf(700)]);
$reset();
$put($picture['key'], 'v0');
\craft\elements\Entry::$blocks = [$galleryBlock($folderUid(30))];
\craft\db\Query::$tables['{{%contentiq_entry_syncs}}'] = [['element_id' => 90, 'locked' => 1]];
$worker();
[$values, $result] = $ctaSync();
check('... nor into one, and the report says where it went', [false, 1, $result['galleryWarnings']], [$folderOf(500) === 30, count($result['galleryWarnings']), $result['warnings']]);

// Created first by the page that uses it, inside that page's preparation.
$reset();
$put($picture['key'], 'v0');
$worker();
$svc = newSharedService();
(new ReflectionProperty(ImportService::class, '_config'))->setValue($svc, ['assetFolderStrategy' => 'sitemap', 'allowPrivateAssetUrls' => true]);
callPrivate($svc, '_preparePageAssetTargets', [['document' => ['path' => ['Page']]], callPrivate($svc, '_getConfig'), false]);
$hostResult = ['warnings' => []];
callPrivate($svc, '_resolveSharedHostBlock', [$ctaPage['blocks'][0], &$hostResult, false]);
check('created by a host page: the image goes to that page’s folder', [[500], 10, []], [$svc->saves[0]['values']['image'] ?? null, $folderOf(500), $hostResult['warnings']]);
$svc->importPage($ctaPage);
check('... and the Call to Action page’s own sync leaves it there', [[500], 10], [$svc->saves[1]['values']['image'] ?? null, $folderOf(500)]);
// The same page locked: only its files are filed, and nothing moves.
$lockedCtaSync = function (array $page) use ($ctaPlugin, $worker, $lockedImports): array {
    $worker();
    $ctaPlugin->imports = $lockedImports;

    return $lockedImports->importPageAssetsOnly($page);
};
$ctaFiles = ['assets' => [$picture + ['folder' => 'Team']]] + $ctaPage;
$filedIn(10);
$out = $lockedCtaSync($ctaFiles);
check('locked: a file Craft has stays where it is', [10, 0, 1, 0], [$folderOf(700), $out['pageAssets']['relocated'], $out['pageAssets']['reused'], $fpSite->saved]);
$reset();
$put($picture['key'], 'v0');
$lockedCtaSync($ctaFiles);
check('... and a new one goes to its ContentiQ folder under the asset folder', 'contentiq/team', $fpFolders->paths[$folderOf(500)]);
$reset();
$put($picture['key'], 'v0');
$fpSite->element(700, 'cta-jpg', null, $fpFolders->ensureFolderByFullPathAndVolume('contentiq/team', null)->id);
$out = $lockedCtaSync($ctaFiles);
check('a file in a sub-folder with no key row is reused, not downloaded again', [1, 0], [$out['pageAssets']['reused'], $fpSite->saved]);

// Replaced in ContentiQ: the old copy's row has been set aside.
$filedIn(10);
\craft\db\Query::$tables[$syncs][0]['image_key'] = "{$picture['key']}#replaced-70";
$worker();
[$values] = $ctaSync();
check('a replaced image arrives as a new file, and the old one stays', [[500], 30, 10], [$values['image'] ?? null, $folderOf(500), $folderOf(700)]);
\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = $prevCtaPlugin;

echo "\nFiles put elsewhere: folders are counted, not files\n";

$putElsewhere = function (string $second) use ($fresh, $lockedElsewhere, $fpImages, $fpFolders, $galleryBlock, $folderUid, $put, $shared): array {
    $lockedElsewhere(1);
    $fresh();
    $fpFolders->paths[50] = 'contentiq/other';
    \craft\elements\Entry::$blocks[] = $galleryBlock($folderUid(50));

    foreach (['1/340/m.jpg' => 'contentiq/page/gallery', '1/340/n.jpg' => $second] as $key => $folder) {
        $put($key, 'v0');
        $fpImages->importFromField(['key' => $key, 'url' => 'http://127.0.0.1/' . $key, 'filename' => basename($key)], folderPathOverride: $folder);
    }

    return $fpImages->folderWarnings();
};
check('two files meant for one folder: one folder', ['2 files aren’t in their usual folder because a locked page’s gallery shows that folder. Unlock that page, then sync this one again.'], $putElsewhere('contentiq/page/gallery'));
check('two folders: two folders', ['2 files aren’t in their usual folders because a locked page’s gallery shows those folders. Unlock that page, then sync this one again.'], $putElsewhere('contentiq/other'));

date_default_timezone_set($prevZone);

\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = $prevPlugin;
\Craft::$app = $prevApp;

// -----------------------------------------------------------------------------
// A Call to Action page's images (1.47.1): the real ImageImportService, with
// Craft's assets, folders, rows and downloads held in memory.
// -----------------------------------------------------------------------------
echo "\nA Call to Action page prepares its own images\n";

require_once __DIR__ . '/fixtures/craft-asset-stubs.php';
require_once __DIR__ . '/fixtures/craft-web-stubs.php';

$ctaSite = new class {
    public array $folders = [];
    public array $moves = [];
    public int $downloads = 0;
    public bool $downloadFails = false;
    public int $nextAsset = 500;

    public function folder(string $path): \craft\models\VolumeFolder
    {
        $id = array_search($path, $this->folders, true);

        if ($id === false) {
            $this->folders[$id = count($this->folders) + 1] = $path;
        }

        return new \craft\models\VolumeFolder($id, 1);
    }
};
\Craft::$guzzle = new class($ctaSite) {
    public function __construct(private object $site) {}

    public function request(string $method, string $url, array $options): object
    {
        file_put_contents($options['sink'], 'picture');

        return new class($this->site->downloadFails) {
            public function __construct(private bool $fails) {}
            public function getStatusCode(): int { return $this->fails ? 404 : 200; }
        };
    }
};
\Craft::$app = new class($ctaSite) {
    public function __construct(private object $site) {}

    public function getVolumes(): object
    {
        return new class {
            public function getVolumeByHandle(string $handle): ?\craft\models\Volume { return $handle === 'missing' ? null : new \craft\models\Volume(1); }
        };
    }

    public function getAssets(): object
    {
        return new class($this->site) {
            public function __construct(private object $site) {}
            public function ensureFolderByFullPathAndVolume(string $path, $volume, bool $justRecord = true): object { return $this->site->folder($path); }
            public function findFolder(array $criteria): ?object
            {
                $path = rtrim($criteria['path'], '/');

                return in_array($path, $this->site->folders, true) ? $this->site->folder($path) : null;
            }
            public function moveAsset($asset, $folder): bool
            {
                $this->site->moves[] = $asset->id;

                return true;
            }
        };
    }

    public function getConfig(): object
    {
        return new class {
            public function getGeneral(): object { return (object)['devMode' => true]; }
            public function getConfigFromFile(string $name): array { return []; }
        };
    }

    public function getPath(): object { return new class { public function getTempPath(): string { return sys_get_temp_dir(); } }; }

    public function getElements(): object
    {
        return new class($this->site) {
            public function __construct(private object $site) {}
            public function saveElement($asset): bool
            {
                [$folder, $filename] = explode('}', $asset->newLocation);
                \craft\elements\Asset::make($this->site->nextAsset, $filename, (int)substr($folder, strlen('{folder:')));
                $asset->id = $this->site->nextAsset++;
                $this->site->downloads++;

                return true;
            }
        };
    }

    public function getDb(): object
    {
        return new class {
            public function columnExists(string $table, string $column): bool { return true; }

            public function beginTransaction(): object
            {
                return new class {
                    public function commit(): void {}
                    public function rollBack(): void {}
                    public function getIsActive(): bool { return false; }
                };
            }

            public function createCommand(): object
            {
                return new class {
                    private array $_insert = [];
                    public function insert(string $table, array $values): static { $this->_insert = [$table, $values]; return $this; }
                    public function update(string $table, array $values, array $where): static { return $this; }
                    public function delete(string $table, array $where): static { return $this; }
                    public function execute(): int
                    {
                        if ($this->_insert !== []) {
                            \craft\db\Query::$tables[$this->_insert[0]][] = ['id' => count(\craft\db\Query::$tables[$this->_insert[0]] ?? []) + 1] + $this->_insert[1];
                        }

                        return 1;
                    }
                };
            }
        };
    }
};

$ctaPlugin = (object)['nodes' => $sharedPlugin->nodes, 'imports' => $fakePlugin->imports, 'images' => null, 'assetRekey' => new class {
    public function forgetFingerprints(): void {}
    public function fingerprintFor(string $key): ?array { return null; }
}];
$prevCtaPlugin = \matrixcreate\contentiqimporter\ContentIQImporter::$plugin;
\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = $ctaPlugin;

$picture = ['key' => '1/9/cta.jpg', 'url' => 'http://127.0.0.1/1/9/cta.jpg', 'filename' => 'cta.jpg'];
$ctaPage = sharedCase($sharedContract, 0);
$ctaPage['blocks'][0]['fields']['image'] = $picture;

$ctaReset = function () use ($ctaSite): void {
    [$ctaSite->folders, $ctaSite->moves, $ctaSite->downloads, $ctaSite->downloadFails, $ctaSite->nextAsset] = [[], [], 0, false, 500];
    \craft\elements\Asset::$store = [];
    \craft\db\Query::$tables['{{%contentiq_asset_syncs}}'] = [];
    // No gallery anywhere, whatever the tests above left.
    [\craft\elements\Entry::$blocks, \craft\elements\Entry::$blockReadFails] = [[], false];
    \craft\db\Query::$tables['{{%contentiq_entry_syncs}}'] = [];
};
// A worker that has prepared nothing.
$ctaSync = function (?array $page = null) use ($ctaPage, $ctaPlugin): array {
    $ctaPlugin->images = new \matrixcreate\contentiqimporter\services\ImageImportService();
    $svc = newSharedService();
    (new ReflectionProperty(ImportService::class, '_config'))->setValue($svc, ['assetFolderStrategy' => 'sitemap', 'allowPrivateAssetUrls' => true]);
    $result = $svc->importPage($page ?? $ctaPage);

    return [$svc->saves[0]['values'] ?? [], $result['warnings']];
};

$ctaReset();
[$values, $warnings] = $ctaSync();
check('first page of a fresh worker: it gets its image, in the asset folder', [[500], 'contentiq', []], [$values['image'] ?? null, $ctaSite->folders[\craft\elements\Asset::$store[500]->folderId ?? 0] ?? null, $warnings]);
[$values] = $ctaSync();
check('an entry with an image keeps it, with no second download', [[500], 1], [$values['image'] ?? null, $ctaSite->downloads]);

$ctaReset();
$ctaSite->downloadFails = true;
[$values, $warnings] = $ctaSync();
check('a failed download leaves the field as it was, and says so once', [false, ['Could not import image "1/9/cta.jpg" — see the Craft log for details.']], [array_key_exists('image', $values), $warnings]);
$none = $ctaPage;
$none['blocks'][0]['fields']['image'] = null;
[$values] = $ctaSync($none);
check('no image in the payload: cleared', [[], []], [$values['image'] ?? null, $values['desktopBackgroundImage'] ?? null]);

$ctaReset();
$hostFolder = $ctaSite->folder('contentiq/host-page')->id;
\craft\elements\Asset::make(700, 'cta.jpg', $hostFolder);
\craft\db\Query::$tables['{{%contentiq_asset_syncs}}'] = [['id' => 1, 'element_id' => 700, 'image_key' => $picture['key']]];
[$values] = $ctaSync();
check('a file in a host page’s folder is used there, not moved', [[700], [], $hostFolder, 0], [$values['image'] ?? null, $ctaSite->moves, \craft\elements\Asset::$store[700]->folderId, $ctaSite->downloads]);

// The same page locked: only its files are filed, and nothing moves.
$lockedCtaSync = function () use ($ctaPage, $picture, $ctaPlugin): array {
    $ctaPlugin->images = new \matrixcreate\contentiqimporter\services\ImageImportService();
    $svc = newSharedService();
    (new ReflectionProperty(ImportService::class, '_config'))->setValue($svc, ['assetFolderStrategy' => 'sitemap', 'allowPrivateAssetUrls' => true]);

    return $svc->importPageAssetsOnly(['assets' => [$picture + ['folder' => 'Team']]] + $ctaPage);
};
$ctaReset();
$hostFolder = $ctaSite->folder('contentiq/host-page')->id;
\craft\elements\Asset::make(700, 'cta.jpg', $hostFolder);
\craft\db\Query::$tables['{{%contentiq_asset_syncs}}'] = [['id' => 1, 'element_id' => 700, 'image_key' => $picture['key']]];
$out = $lockedCtaSync();
check('locked: a file Craft has stays where it is', [[], 0, 1], [$ctaSite->moves, $out['pageAssets']['relocated'], $out['pageAssets']['reused']]);
$ctaReset();
$lockedCtaSync();
check('... and a new one goes to its ContentiQ folder under the asset folder', 'contentiq/team', $ctaSite->folders[\craft\elements\Asset::$store[500]->folderId ?? 0] ?? null);
$ctaReset();
\craft\elements\Asset::make(700, 'cta-jpg', $ctaSite->folder('contentiq/team')->id);
$out = $lockedCtaSync();
check('a file in a sub-folder with no key row is reused, not downloaded again', [1, 0], [$out['pageAssets']['reused'], $ctaSite->downloads]);

// A wrong assetVolume only matters when there is a picture to import.
$wrongVolume = function (?array $image, ?array $background) use ($ctaPage, $ctaPlugin): array {
    $ctaPlugin->images = new \matrixcreate\contentiqimporter\services\ImageImportService();
    $svc = newSharedService();
    (new ReflectionProperty(ImportService::class, '_config'))->setValue($svc, ['assetVolume' => 'missing']);
    $page = $ctaPage;
    $page['blocks'][0]['fields']['image'] = $image;
    $page['blocks'][0]['fields']['background_image'] = $background;
    $result = $svc->importPage($page);

    return [$result['success'], count($svc->saves)];
};
check('wrong volume, no image: imports as before', [true, 1], $wrongVolume(null, null));
// A worker that synced a page before: none of its image target is left.
$ctaPlugin->images = new \matrixcreate\contentiqimporter\services\ImageImportService();
$ctaPlugin->images->prepare('images', 'contentiq/page-before');
$svc = newSharedService();
(new ReflectionProperty(ImportService::class, '_config'))->setValue($svc, ['assetVolume' => 'missing']);
$bare = $ctaPage;
$bare['blocks'][0]['fields']['image'] = null;
$result = $svc->importPage($bare);
check('... with nothing of the page before’s target, and no tidy', [true, null, null, false], [$result['success'], $ctaPlugin->images->getPreparedVolume(), $ctaPlugin->images->getPreparedFolderPath(), array_key_exists('galleryWarnings', $result)]);
check('wrong volume with an image: the page fails, nothing saved', [false, 0], $wrongVolume($picture, null));
check('... or with only a background image', [false, 0], $wrongVolume(null, $picture));

\matrixcreate\contentiqimporter\ContentIQImporter::$plugin = $prevCtaPlugin;

// -----------------------------------------------------------------------------
// Summary.
// -----------------------------------------------------------------------------
echo "\n" . ($failures === 0 ? "OK" : "FAILED") . ": {$passes} passed, {$failures} failed\n";

exit($failures === 0 ? 0 : 1);
