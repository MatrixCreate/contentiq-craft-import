# Block mapping — from ContentiQ blocks to Craft Matrix

What this doc covers: how a ContentiQ page's `blocks[]` array becomes a Craft
`contentBlocks` Matrix field (and the handful of things that live outside
that Matrix — hero, cards, call-to-action, SEO). The declarative mapping
table, the builder that walks it, the ProseMirror-to-HTML renderer, and the
non-obvious rules for text columns, grouping, cards resolution, and the
diff-aware write path. Verified against code 2026-09-04.

---

## Mental model

Every block in a ContentiQ export is a `{type, fields, notes, id}` object.
`MatrixBuilder` turns each one into a Craft "outer" contentBlocks entry
(`text`, `textAndMedia`, `faq`, `cards`, …), most of which wrap a nested
"inner" Matrix field (`textBlocks`, `accordionItems`, `card`, …). The whole
shape — which Craft entry type a ContentiQ block type becomes, which fields
it carries, and how its inner Matrix is populated — is data, not code: it
lives in `src/config/defaults.php`. `MatrixBuilder` (`src/services/
MatrixBuilder.php`) is a generic interpreter for that data; adding a new
block type is a defaults.php edit, not a MatrixBuilder change. `ImportService`
(`src/services/ImportService.php`) orchestrates the whole page — it calls
MatrixBuilder for ordinary blocks, then handles the handful of things that
don't fit the Matrix shape (hero, call-to-action, cards cross-page
references, SEOmatic) itself, and does the actual Craft save.

Rich text everywhere here is ContentiQ's own `ContentNode[]` JSON, not raw
ProseMirror — `NodesRenderer` (`src/services/NodesRenderer.php`) is the one
place that turns those nodes into the HTML string CKEditor fields expect. A
second, unrelated node shape — the raw ProseMirror `content` AST ContentiQ
stores for collection children — is rendered by the same class through a
parallel set of methods; see "NodesRenderer" below.

**Notes → `contentiqNotes`.** A block's `notes` is written to `contentiqNotes`
on its outer entry (grouped blocks' notes joined with `"\n\n"`). The page-level
`document.notes` has no field of its own on any site's `pages` entry type, so
it is PREPENDED to every outer block entry's `contentiqNotes`:
`trim(page notes) . "\n\n" . block notes`, either alone when the other is
empty, field omitted when both are. `ImportService::_pageNotes()` hands it to
`MatrixBuilder::build()`'s `$pageNotes` param. Hero gets no notes field.

---

## The declarative mapping system

`src/config/defaults.php` is the single source of truth for block → Craft
shape. Read its header comment directly — it documents every mode, handler
type, and special key precisely; this doc gives you the shape and the traps,
not a re-typed copy (it will drift). Per block type, a mapping is: `outerType`
(the Craft contentBlocks entry type handle), `outerFields`
(`[contentiqKey => [craftHandle, handlerType]]`, set on the outer entry),
and `innerMatrix` — either `null` or `{outerField, innerType, mode, fields}`
describing the nested Matrix.

**Modes**, in one line each:
- `single` — one inner entry, built straight from the block's own fields.
- `repeated` — one inner entry per item in a `sourceKey` array (FAQ items, cards).
- `grouped` — MatrixBuilder pre-merges *consecutive* blocks of the same type
  into one outer entry with one inner entry per source block (`text_and_media`
  is the only current user — see "Text & Media grouping").
- `text_columns` — a bespoke split between the outer entry's own rich text
  field and its inner Matrix; `text` is the only user (see "Text blocks").

**The `'_block'` special key.** When a mapping's `contentiqKey` is `'_block'`
(in `outerFields` or `innerMatrix.fields`), the handler receives the block's
entire `fields` array instead of one value — used wherever the Craft output
depends on more than one source key at once (USP's heading+items, text-and-
media's mediaType+image routing).

**Handler types** are a fixed vocabulary dispatched by
`MatrixBuilder::_resolveFieldByHandler()` — read that match arm for the
exhaustive list. Most are one-line converters (plain string → `<p>`, `{level,
text}` → `<hN>`); the ones with real behaviour (`mediaNodes`, `textMediaMedia`,
`faqNodes`, `collectionSection`) are covered in their own sections below.

**Bracketed text is content.** A standalone bracketed string —
`[Infographic 1]`, `[Client quote]`, `[Product category grid]` — is a note
ContentiQ's authors leave for the CMS-side editor, and it imports verbatim
into richText like any other copy. `NodesRenderer` does no placeholder
filtering at all.

There are exactly **two exceptions**, both for the same reason: the CMS renders
something into that space, so the placeholder would sit as literal text
directly above the real thing. `_handleCollectionListingNodes()` (Collection
Listing intro, matching only "listing"/"grid") and `_handleGalleryNodes()`
(Image Gallery richText, matching only "gallery"/"galleries") each run their
own narrow regex — read those two methods for the exact patterns. (`_handleGalleryNodes()` also lifts `ctaButton` nodes out of the richText into the block's `actionButtons` Matrix, like `_handleMediaNodes()`; a button written mid-flow therefore moves to the bottom, and `[]` is emitted when there are none so a re-sync clears old buttons; a layout without `actionButtons` keeps the inline anchors and warns once.) Both are
vocabulary-limited, both are scoped to a single block's single field, and
neither touches brackets inside a sentence. Everywhere else, including the same
words typed inside a Custom block, the text is written through verbatim.

**Per-project overrides.** `config/contentiq.php`'s `'blockOverrides'` key
replaces a block's *entire* definition — not merged field-by-field.
`MatrixBuilder::prepare()` does `array_replace($defaults, $overrides)` once
per run; there is no partial-override mechanism.

**`content_types` is not a block mapping.** It's a separate table in the
same file, routing collection-child `content_type` slugs (blog, case
studies, team, …) to a Craft section/entry type/content field —
`MatrixBuilder::prepare()` explicitly `unset()`s it before merging. See
docs/import-pipeline.md for the collection-child path.

---

## MatrixBuilder — prepare() / build()

`prepare(array $config)` merges defaults + overrides into `$this->_mapping`
once per run; every other public method reads that cached mapping.

`build(array $blocks, ...)` does, in order:
1. `_groupConsecutiveBlocks()` — pre-merges consecutive `mode: grouped`
   blocks of the same type into one `_groupedBlocks` item; everything else
   passes through unchanged.
2. Walks the (possibly grouped) list. Unknown block types are skipped with a
   warning. `call_to_action` blocks are emitted as bare `['type' =>
   'callToAction', '_cta' => true]` placeholders — ImportService resolves
   the real CTA entry and patches `chooseCallToAction` into these
   placeholders afterwards (build() itself never touches the CTA tables).
3. For every other type, resolves outer fields, then inner Matrix data
   according to the mapping's `mode`.

**Matrix key format.** Every emitted key is either `'new{N}'` (create) or an
integer (update the existing nested element in place) — this is Craft's own
rule for nested Matrix save data, not something this plugin invented. By
default every key MatrixBuilder emits is `'new{N}'`; the only way an integer
key appears is the diff-aware `preserveBlockIdentity` path (its own section
below).

**⚠️ Hazard — deliberately empty inner-Matrix arrays.** When a block's inner
Matrix has nothing to write (e.g. a `text_columns` single-column block with
no second column), MatrixBuilder still emits the outer field with an *empty*
array (`['textBlocks' => []]`), not an omitted key. **This is what tells
Craft to delete inner blocks a previous import left behind.** Writing the
key only when there's content would leave a page that used to have a second
column, and no longer does, rendering the stale one forever — Craft only
prunes a Matrix field's nested elements when told the full current set; an
omitted key means "leave it alone." Same rule wherever a mode can
legitimately produce zero inner entries.

---

## NodesRenderer — ContentNode[] and raw ProseMirror, two different inputs

`NodesRenderer` has two independent rendering paths that happen to share a
class and a mark-rendering helper. Do not conflate them.

**`render(array $nodes)`** — the everyday path, used by nearly every handler
in MatrixBuilder. Consumes ContentiQ's own serialised `ContentNode[]` shape
(`{type: 'heading', level, text, content?}`, `{type: 'list', items,
itemContents}`, etc. — a flat, block-shaped array, not a ProseMirror doc).
`_renderNode()`'s `match` is the exhaustive list of what's handled
(`heading`, `paragraph`, `blockquote`, `list`/`ordered_list`/`unordered_list`,
`faq_items`, `table`, `ctaButton`); unknown types render to `''` silently.
Every node type prefers its `content` array (inline marks, via
`renderInlineContent()`/`_wrapMark()`) and falls back to plain `text` when
`content` isn't present.

**`renderDocument(?array $doc)`** — used only for collection children, which
carry a raw ProseMirror `content` AST (`pages.content` from the ContentiQ
DB) instead of ContentiQ's serialised blocks. Accepts either a doc node
(`{type:'doc', content:[...]}`) or a bare content array. `_renderDocNode()`
is a *separate* match arm handling ProseMirror's own type names (`heading`
via `attrs.level`, `paragraph`, `blockquote`, `bulletList`/`orderedList`/
`listItem`, `horizontalRule`, `hardBreak`, `image`, `table`, `details`) — not
aliases of the `render()` node types; the two paths take genuinely different
input shapes for nodes that share a type name (`paragraph`, `heading`,
`blockquote`, `table`). Other types render to `''` silently, and a
`tableRow`/`tableCell`/`tableHeader` reached outside a `table` is skipped too.

**Tables and details in raw docs (1.42.0).** `_renderDocTable()` emits
`<thead>` for the leading rows whose cells are all `tableHeader` (`<th>`),
everything else in `<tbody>` (`<td>`). If a header cell's `rowspan` reaches past
the last header row there is no `<thead>` at all — every row goes in `<tbody>`
(`<th>` kept). `colspan`/`rowspan` come only from `attrs`, cast to int, clamped
1..100 (non-numeric → 1), written only when > 1; no other cell/table attr
(`colwidth`, `style`, `class`…) is ever emitted. A cell holding one paragraph
is unwrapped to inline content, otherwise each block goes through
`_renderDocNode()`; ragged rows are emitted as given. `_renderDocDetails()`
emits `<details><summary>` inline summary `</summary>` body blocks
`</details>`; with no summary text it emits the body blocks only. Nothing
inline is ever emitted outside `<summary>`. Both recurse through blockquotes
and list items, since those already call `_renderDocNode()`.

**Purifier / CKEditor caveat.** Tables survive Craft's HTML purifier.
craft-starter's `articleBody` and `contentiqContent` carry the details/summary
allow-list (a craft-starter change made alongside 1.42.0). On a site WITHOUT
the starter's ckeditor-accordion module (its purifier hook), the purifier
strips `<details>`/`<summary>` on save; on a site WITHOUT the field's CKEditor
`htmlSupport` allow-list, CKEditor drops them when the entry is opened and
saved in the CP. Either way the stored result is the summary text followed by
valid paragraphs. Existing sites need the field change by hand (see
craft-starter's AGENTS.md).

**Blockquote — two independent implementations (2026-08-20).**
`_renderBlockquote()` (the `render()` path) treats blockquote as a flat node
carrying inline `content`/`text`, wrapping it in `<blockquote><p>…</p>
</blockquote>` (CKEditor's Block Quote feature expects a paragraph inside).
`_renderDocBlockquote()` (the `renderDocument()` path) treats it as the
nested ProseMirror shape — block children, not inline text — and wraps
`<blockquote>` around each child rendered through the block-node recursion,
so a list inside a quote keeps its own `<ul>`/`<li>` markup. Both return
`''` for an empty blockquote — check which shape your caller actually has
before reusing either.

**`extractHeading(?array $doc, int $level = 1)`** — pulls the first heading
of a given level out of a raw ProseMirror doc, returning its plain text
(marks stripped) plus the doc with that node removed. Used by collection-
child routing (`content_types[...]['headingField']`) to lift an H1 into a
dedicated title-ish field so it isn't rendered twice in the body. No match ⇒
`text: null`, doc returned unchanged.

`renderInlineContent()` is public so MatrixBuilder/ImportService can render
a heading's inline marks directly without a full node array — used by hero
heading/subheading rendering.

---

## Text blocks — the column split

The Craft Starter's `text` entry type carries the **first** column's rich
text on the outer entry itself (`richText`); the `textBlocks` inner Matrix
holds at most one *further* column. `text_columns` mode
(`MatrixBuilder::_buildBlock()`'s `text_columns` branch) implements this:

- `columns: 'singleColumn'` → everything goes to the outer `richText`; inner
  Matrix is empty.
- `columns: 'twoColumns'`, a heading found in the nodes → nodes up to and
  including the first heading go to outer `richText`; the remainder becomes
  one inner `textBlock`.
- `columns: 'twoColumns'`, no heading found → same as singleColumn (nothing
  to split on).

**The pre-split-layout fallback.** Lifting the first column onto the outer
entry only happens when `_entryTypeHasField()` (memoized per entry-type +
field-handle pair) confirms the outer entry type actually has the
`firstColumnField` (`richText`) the mapping names. A Starter fork that
predates this split has no such field — writing to an unrecognised handle
inside nested Matrix save data is **silently swallowed by Craft**
(`Matrix::_createEntriesFromSerializedData()` catches
`InvalidFieldException`), so without the probe the column would vanish with
no error. When the probe comes back negative, the importer falls back to the
pre-split shape (every column as an inner `textBlock`) and raises one page
warning naming the entry type and missing field — the same guard pattern
the hero `heroStyle` check uses. Drop `firstColumnField` entirely in a
`blockOverrides` entry to opt a project back into the pre-split behaviour
with no warning at all.

**Existing content still has the old shape until migrated.**
`m260821_113000_lift_text_block_rich_text` is a **content migration that
lives in `craft-starter`**, not this plugin's repo — it moves a page's
first inner block's Rich Text (and any CKEditor chips it owns) up onto the
outer block, then soft-deletes the now-redundant inner block. A target
project that hasn't run it still has the pre-split shape in its database
even after this plugin starts writing the new shape on the next sync.

---

## Text blocks — nested action buttons

A Text block's `ctaButton` nodes (in either the outer `richText` or a
`textBlocks` inner column) become **CKEditor nested entries** of entry type
`actionButtons` — never the inline `<a class="btn...` tag every other
richText field still gets — gated by the `textBlockNestedButtons` config
block in `defaults.php` (see its header comment for exactly what each key
controls; `blockOverrides`-replaceable like every other mapping here).
`NodesRenderer::renderSegmented()` is what makes this possible: it splits a
Text column's nodes into an ordered `{html}`/`{buttons}` segment list
instead of one flat HTML string, so `MatrixBuilder` can write the prose
segments straight into `richText` and hand the button segments off
separately.

**Two-phase save, because a nested entry has no placeholder id.** Unlike a
Matrix field's own `'new1'`-style keys, a CKEditor nested entry must already
exist as a real, saved element before it can appear in the HTML — its HTML
purifier strips any other marker on save (see `NodesRenderer`'s class
docblock). So MatrixBuilder's `build()` only ever writes the *prose* to
`richText` (button runs stripped, queued in the `pendingNestedButtons` side
channel it returns alongside `blockKeyConsumption`); once the owner entry
has actually saved and has a real id, `ImportService::_writeNestedActionButtons()`
creates the nested entries against it, splices `<craft-entry
data-entry-id="…">` tags into the right spots, and re-saves just that block.
It reuses the same outer-key → saved-block positional zip
`_recordBlockSyncMap()` already does (Craft preserves Matrix key emission
order), and re-runs on every sync — any previously-created nested entries
for that block/field are deleted first, so `preserveBlockIdentity` keeping a
block's element id alive across syncs never piles up duplicates.

**Craft never cleans these up on its own — a separate pre-save sweep is
required.** `craft\ckeditor\Field` has no `beforeElementDelete()`/
`afterElementDelete()` override, unlike `craft\fields\Matrix`, which calls
`entryManager()->deleteNestedElements()` when its owner is soft-deleted. So
on a plain re-sync (`preserveBlockIdentity` OFF, the default), the outer
`contentBlocks` Matrix soft-deletes the OLD Text block as part of its own
whole-page-replace write, but the `actionButtons` entries that old block
owned are never touched — they'd stay live and orphaned, one extra set per
sync, forever. `ImportService::_deleteStaleNestedActionButtons()` sweeps
them explicitly, reading the entry's CURRENT blocks and deleting their owned
`actionButtons` entries BEFORE the replacing save runs — called from both
`importPage()`'s and `_importCollectionChild()`'s existing-entry branches,
never on create (nothing to sweep yet).

**Fallback.** A richText field that isn't a genuine `craft\ckeditor\Field`,
or whose CKEditor config doesn't allow the `actionButtons` entry type,
renders every button in today's inline `<a>` markup instead — a page
warning either way, never a silently dropped button. The same fallback
covers an individual nested-entry save failure, scoped to just that one
button run.

---

## Text & Media grouping

`_groupConsecutiveBlocks()` merges consecutive `text_and_media` blocks in
the JSON into one `textAndMedia` outer entry with one `textAndMediaBlock`
inner entry per source block. A non-`text_and_media` block breaks the run
and starts a new group (or a plain block). The outer entry's `blockLayout`
(left/right position) is set once, from the **first** block in the group
only — a group with alternating layouts in ContentiQ still gets a single
position on the Craft side; the template alternates image sides visually,
not the data.

**Media type is per inner block**, resolved by the `textMediaMedia` handler
(receives the whole inner block via `'_block'`) from that block's
`media_type` (`image` | `backgroundImage` | `video`, whitelisted). When
`media_type` is absent (older ContentiQ) the legacy `layout === 'background'`
maps to `backgroundImage`, anything else to `image`. ContentiQ still emits
`layout: 'background'` as a shadow when `media_type` is `backgroundImage`;
`_handleTextMediaLayout()` maps it (like any unknown value) to `text-left`,
and the outer `blockLayout` comes from the first block only. Per-item layout
alternation is therefore not representable in Craft (the template alternates
by CSS).
- `image` → `mediaType: image`; image → the `image` field. Left/right
  position comes from the outer `blockLayout`, not this handler.
- `backgroundImage` → `mediaType: backgroundImage`; the block's `image`
  becomes `desktopBackgroundImage`, and the optional `mobile_image` becomes
  `mobileBackgroundImage` — **falling back to the desktop image when no
  mobile image was supplied**, so mobile never drops to the template's
  global placeholder. This fallback is specific to text-and-media's
  background media; it does not apply to the hero block (see "Hero" below).
- `video` → `mediaType: video` plus a nested `videoBlock` ContentBlock value
  from the wire `video: {source, asset, url, poster}`. The ContentBlock value
  is wrapped as `videoBlock => ['fields' => [...]]` — Craft's ContentBlock
  only reads `fields` from serialized data, so an unwrapped value is silently
  dropped (same shape as the hero write):
  - `streaming` → `{videoSource: 'streaming', videoUrl: <url>}` (plain
    http(s) URL string; the oEmbed field normalises it).
  - `asset` → `{videoSource: 'asset', videoAsset: [assetId]}`; the file is
    imported through `ImageImportService::importFromField()` into the same
    images-volume page folder as images, with the larger `maxVideoBytes` cap
    (default 200 MiB, applied by video file extension; images/documents stay
    at 25 MiB).
  - The optional wire `video.poster` (image object; empty shape = none) is
    written to `videoBlock.alternativePosterImage` as `[assetId]` for either
    source, via the normal image import path (alt text as for images). A
    missing `alternativePosterImage` handle raises a page-report warning and
    the rest of the video is still written. `playVideo` is a CMS-editor
    choice and is never written.
  - Missing handles never fail the page (hero precedent): no `videoBlock` on
    `textAndMediaBlock`, or an asset-source video without `videoSource` /
    `videoAsset`, raises a page-report warning and the block falls back to
    `mediaType: image` with no image. A streaming video missing only
    `videoSource` still writes `videoUrl` (warning).
  - An empty video (no URL / no file), a non-http(s) URL, or a video asset
    import that returns null keeps `mediaType: video` and raises a
    page-report warning.
  - A block-placed video is not also emitted in `files[]` (ContentiQ
    subtracts it); the plugin keys assets by `asset_key` anyway, so a
    duplicate would reuse, not double-import.

**CTA buttons are lifted, not rendered inline.** The `mediaNodes` handler
(used for this block's `richText`) filters `ctaButton` nodes out of the
rendered HTML and emits them as `actionButtons` Matrix entries instead of
raw `<a>` tags — the same treatment `faqNodes`/`buttonNodes` give FAQ and
price-list buttons.

---

## Cards block

ContentiQ's `fields.mode` selects one of three paths, all resolved in
`MatrixBuilder::_buildBlock()`'s cards special-case and
`_buildCardsByMode()`; the block itself is always an `entryCards` outer
entry:

- **`detected`** — inline card items in the payload. **Default (1.38.0): each
  card becomes a STANDALONE entry** in the Cards channel section and is
  related from the block's `entries` field (see "Standalone cards" below).
  The nested `card` Matrix rows (`cardsInThisBlock: manual`) are now only a
  fallback for installs with no Cards section.
- **`pages`** — the block references specific pages by slug.
- **`children`** — the block references a parent page whose children should
  render as cards.

### Standalone cards (detected mode, default)

Configured by the `standalone` key of the `cards` mapping in `defaults.php`:

```php
'standalone' => [
    'section'       => 'cards',          // channel section handle
    'entryType'     => 'standaloneCard', // entry type handle
    'relationField' => 'entries',        // entries field on the entryCards block
    'fields' => [                        // contentiqKey => [craftHandle, handler]
        'heading' => ['title',     'cardTitle'],
        'body'    => ['cardText',  'nodes'],
        'image'   => ['cardImage', 'image'],
        'button'  => ['cardLink',  'cardLink'],
        'buttons' => ['actionButtons', 'cardButtons'],
    ],
],
```

Target entry type: native title plus `cardImage` (Assets), `cardText`
(CKEditor) and `cardLink` (verbb Hyper). There is **no `showActionButton`**
on a standalone card and the importer never writes one.

Field mapping:

- **Title** — the heading reduced to plain text: tags stripped, entities
  decoded, whitespace collapsed, capped at 255 characters, falling back to
  `Card {position}` (1-based) when empty (`helpers/CardTitle`).
- **Card Title** — the starter's `standaloneCard` has a required plain-text `cardTitle` field. `buildStandaloneCardSpecs()` mirrors the final entry title (including the `Card {position}` fallback) into it, only when the layout has the field (probed; no warning when absent). Syncs save with validation off, so the importer never failed on it, but the CP refused to save a synced card with it blank.
- **Body** — the usual `NodesRenderer` HTML into `cardText`.
- **Image** — the existing `ImageImportService` path into `cardImage` (the
  field is single-asset; one id is written).
- **Button** — `{label, url, target}` becomes the Hyper Url link
  (`LinkHelper::hyperUrlLink()`, same shape as every other button, wrapped
  in a one-item list). A button with neither label nor url writes `[]`, never
  an omitted key, so a re-sync clears a stale link. Pass 3 later upgrades the
  Url link to an Entry link where the target exists (see "Hyper link fields").
- **Buttons (export schema 1.6.0)** — a card may carry several buttons. The wire
  `buttons` array (all, in order) goes to the card's `actionButtons` Matrix via
  the `cardButtons` handler, using the same `_buildActionButtonsMatrix()` entry
  construction as hero/CTA. Rule: **2+ buttons** write every button; **0 or 1**
  write `[]` (never omitted, so stale rows clear). `cardLink` always holds the
  **first** button (ContentiQ 1.6.0 sends `button = buttons[0]`; 1.5.0 payloads
  send only `button`, which is why no fallback-to-`button` code exists), and the
  starter template ignores `cardLink` when 2+ `actionButtons` rows exist (no
  cover link, buttons render at the bottom). A layout without `actionButtons`
  on `standaloneCard` gets one page warning and stays first-only via `cardLink`.
  **Visible change:** on 1.40 a multi-button card's single link was the *last*
  button; from 1.41 it is the *first*. The children-fallback parser
  (`_splitChildrenFallbackItems`) collects every button too, but its legacy
  nested `card` rows (`cardButtonLink`) have no multi-button field and stay
  first-only.

`cardsInThisBlock` / `useChildPages` are legacy mode fields that upgraded projects have deleted entirely; their absence from the `entryCards` layout is the normal state, so in every mode (pass 1, pass 2 and the legacy branch) they are written only when present and never warned about (setting a field that no longer exists would throw).

The outer block gets `entries => [ids]` in card order. `cardsInThisBlock =
'automatic'` and `useChildPages = false` are written **only if those fields
exist** in the `entryCards` layout (probed with `_entryTypeHasField()`); a
missing one is warned about, not written. A missing `entries` field makes
standalone unusable (fallback below); a missing `richText` drops the block
intro with a warning. The legacy `entryCards` Matrix is emitted as `[]` (when
the field exists) so no stale nested rows survive.

**Fallback.** `MatrixBuilder::standaloneCardsActive()` resolves the section
and entry type by handle (via `CardsService::isAvailable()`, memoized). If
either is missing it warns once per run — *"Cards section 'cards' / entry
type 'standaloneCard' not found — falling back to nested manual cards"* —
and the existing nested path (`innerMatrix`, `cardsInThisBlock: manual`,
`showActionButton` and all) runs unchanged. It is also used when the page has
no ContentIQ document id (nothing to key identity on). A project that
overrides the whole `cards` block via `blockOverrides` without a `standalone`
key keeps the nested behaviour (overrides replace blocks wholesale).

#### Identity, idempotency and pruning

Payload cards carry no per-card id, so identity is
`(page_id, block_id, position)` in **`contentiq_card_syncs`**:

| Column | Type | Notes |
|---|---|---|
| `id` | PK | |
| `page_id` | int, not null | ContentIQ `document.id` |
| `block_id` | varchar(255), not null | payload block `id` (stable across exports — see `preserveBlockIdentity` below); a block without one gets a synthetic `cards-N` (N = ordinal among the page's cards blocks) |
| `position` | int, not null | 0-based card index within the block |
| `element_id` | int, not null | FK → `elements.id`, `ON DELETE CASCADE` |
| `dateCreated`, `dateUpdated`, `uid` | | |

Unique index on `(page_id, block_id, position)`. Created by
`m261009_000001_add_card_syncs_table` and by `Install.php`.

`CardsService::sync()` (modelled on the CTA entry map): for each card
position, if a map row exists **and** its element is live and a
`standaloneCard` in the Cards section, the entry is **updated in place**;
otherwise a new entry is created and the row upserted. Cards are saved
**with validation**, and new cards get an explicit **author** — queue jobs and
the console have no logged-in user, and the `cards` section requires an author:
the owner page entry's author (looked up via `contentiq_entry_syncs`), else the
first admin user (same rule as `cards/migrate`); with neither, the cards are
not created and a warning says why. Existing cards keep their author. Saves are
validated; a failure becomes a page warning (and, for an update,
the existing entry stays related). A stale or foreign mapping (element gone,
trashed, wrong section/type) is treated as unmapped.

**Pruning** then deletes (Craft soft-delete, not disable):

- mapped cards of the block at `position >= new count`;
- mapped cards for any `block_id` of the page that is no longer a cards block
  in the payload (`CardsService::pruneStale()`, called at the end of
  `MatrixBuilder::build()`);
- all cards of a block still present in the payload that no longer writes
  them: `pages` mode, `children` mode with the host page or an empty parent
  slug, or an unrecognised mode (all pruned in pass 1); and `children` with a
  named parent that now resolves (pruned in pass 2). The only paths that keep
  cards are the ones that rewrite them.

Rows are removed with their elements (soft-delete doesn't cascade the FK).

**Dry run** creates, updates and deletes nothing: `CardsService` only reads,
and the planned counts surface as page warnings ("Cards block 'X' (dry run):
would create N, update M and delete K standalone card(s)").

Card text links are not yet covered by the pass-3 link sweep (it walks the
owner entry and CTA entries only).

### `pages` / `children`

**`pages`/`children` defer to pass 2.** These two modes carry no card items
in the block itself — only refs (slugs/ids). MatrixBuilder records a
deferred ref set per block (`result['cardRefs'][$blockIndex]`, in memory
only; it now also carries the `pageId` and `blockId` standalone cards key on)
and returns without building an inner Matrix at all.
`ImportService::resolveCardReferences(array $allCardRefs, array
$slugToEntryId, ...)` runs this pass **after** the whole run's slug → entry
ID map is complete, from every entry point that reaches
`runPostPasses()` — `PostPassJob` (batched, covers CP Sync, CP upload, and
`sync/run` alike, since all three route through the same pipeline; see
[import-pipeline.md](import-pipeline.md#the-job-chain--phase-by-phase)),
the standalone CLI's batch/single import (`ImportController`), and the
sidebar widget sync — a referenced page's Craft entry may not exist yet (or
may be created later in the same batch, for `PostPassJob`) until the whole
run has processed. Resolved blocks are located by `blockIndex` in the
owner's saved `contentBlocks` and **saved directly as elements** — the owner
page entry is never re-saved for this.

**Single-ref `pages` mode.** A `pages`-mode block with exactly one card is
written like any other selection: automatic mode with `entries: [$id]`. (It
used to become a nested manual `card` row with `entry` +
`useEntryCardDetails`; that field exists in no project, so the row is gone.)
**The front-end template expands a single selected parent entry to its
children**, so a one-page selection renders that page's child cards rather
than a card for the page itself — a known property of the template, not
something the importer works around.

**`children` mode, parent == host page** → `useChildPages: true`, resolved
entirely in pass 1 (a live query, nothing to defer). **Arbitrary parent** →
deferred; pass 2 sets `entries: [$parentId]` and the template expands to its
children.

**Children-mode fallback when the parent never resolves** (parent page not
yet exported/in Craft). Rather than leave the block empty, the block's own
retained `intro` nodes are parsed back into cards, using the same pattern
ContentiQ's own detected-mode serialisers use: the card heading level is the
most prominent heading level ≥2 that appears 2+ times. Nodes before the
first such heading become the true intro (rewritten into `richText` so card
content isn't duplicated as prose above the grid); each heading afterwards
starts one card (body = following paragraphs/lists, CTA button if present —
last one wins). No repeating pattern ⇒ no fallback, block stays empty (and
earlier fallback cards are pruned). With standalone cards active
(`MatrixBuilder::buildChildrenFallbackCardSpecs()`) these go through the same
`CardsService::sync()` writer as detected mode, keyed by the ref set's
`(pageId, blockId)`; otherwise `buildChildrenFallbackCards()` builds the
legacy nested rows. The fallback self-heals: once the parent is exported and
resolvable, the next sync rebuilds the block in automatic mode and (pass 2)
prunes the fallback cards.

---

## Hero

Hero is not a `contentBlocks` entry — it writes to a dedicated field on the
page/homepage entry, built by `ImportService::_buildHeroField()` /
`_buildHeroInnerFields()`.

**Two live shapes, probed rather than assumed.** `_detectHeroShape()`
inspects the *destination* entry type's field layout: a field handled
`'hero'` that's a `craft\fields\ContentBlock` instance ⇒ ContentBlock shape
(pages/homepage in the Starter — inner fields nested under `hero.fields`,
handle `heroContent`); otherwise a `heroTitle` handle present anywhere on
the layout ⇒ flat shape (article/caseStudy/team — the same fields sit
directly on the entry as `heroTitle`/`heroRichText`/`heroDesktopImage`/etc,
no wrapper). Neither found falls back to ContentBlock shape. The inner field
*values* are built once, shape-agnostic, by `_buildHeroInnerFields()`; only
the handles (and the wrapper) differ.

**The `heroStyle` field-layout probe is load-bearing, not defensive.** The
`hero` ContentBlock field has its own nested field layout, separate from the
page entry type's layout. Older Starter-based sites predate the `heroStyle`
Dropdown and don't have it there. Setting an unrecognised handle inside a
ContentBlock's nested fields throws `yii\base\UnknownPropertyException` —
and unlike the top-level Matrix save path, Craft's own
`ContentBlock::_createContentBlockFromSerializedData()` does **not** catch
that exception, so an unguarded write would hard-fail the whole save.
`_buildHeroInnerFields()` only adds `heroStyle` when the field's own layout
is unknown (null — assume present) or genuinely has the field; otherwise
skipped silently.

`heroStyle` is whitelist-validated (`textImage`/`textOnly`) and, when
eligible, **always set explicitly** whenever the hero block carries any
other content — an explicit default beats relying on Craft's own field
default, consistent with the whole-page-replace sync model everywhere else
in this plugin. A genuinely empty hero block skips it too, so
`_buildHeroField()`'s "nothing to write" check still treats it as untouched.

**Carousel (`fields.media_mode`).** ContentBlock shape only. Wire keys:
`media_mode` (`singleImage`|`carousel`; whitelisted, absent/garbage ⇒
`singleImage`, same semantics as `hero_style`), `carousel_images[]`,
`carousel_mobile_images[]` (items shaped like `image`). Nested handles, probed
on the `hero` ContentBlock's own layout exactly like `heroStyle` (null layout ⇒
assume present): `heroMediaMode`, `heroCarouselDesktopImages`,
`heroCarouselMobileImages` — overridable via config keys `heroMediaModeField`,
`heroCarouselDesktopField`, `heroCarouselMobileField` (README config example).

- `heroMediaMode` is written explicitly on every sync when the field exists.
- Carousel mode: each item goes through `ImageImportService::importFromField()`
  like `image` (so it is filed in the page's sitemap folder, deduped by key,
  and counted/warned the same way); ids are written in payload order, nulls
  skipped. `desktopImage`/`mobileImage` are left to the payload (empty shapes
  ⇒ keys not written, same as `textOnly`). `hero_style = textOnly` imports no
  carousel images whatever the mode.
- Single-image mode: today's fields, plus any existing carousel field set to
  `[]` so switching back clears stale picks.
- If `heroMediaMode` or either carousel field is missing from the layout while
  the payload says `carousel`: ONE page warning names the missing handle(s),
  the carousel images are skipped (not promoted to `desktopImage`), and the
  hero falls back to single-image mode (`heroMediaMode` written as
  `singleImage` if it exists).
- Flat (legacy) shape: no carousel support; `media_mode = carousel` warns.
- Dry run follows the normal `importFromField($dryRun)` path — nothing extra.
- Additive wire keys; no `schemaVersion` bump (as with `hero_style`).

**Hero video (`fields.hero_style = video`, export schema 1.5.0).** ContentBlock
shape only; Royal Hotel model (two videos, two poster frames). Wire:
`fields.video = {desktop: V, mobile: V|null}`, each `V` the Text & Media shape
`{source:'asset', asset:{key,url,mime,filename}|null, url:null, poster:{key,url,alt,credit,caption}|null}`.
Only `asset` and `poster` are read. **Key on `.asset`, never on `mobile`
truthiness** — a mobile-poster-only hero sends `mobile: {asset: null, poster: X}`.
Built in `_buildHeroInnerFields()` / `_importHeroVideos()`, not `MatrixBuilder`.

- Handles on the `hero` ContentBlock's own layout: `desktopVideo`, `mobileVideo`,
  `desktopPosterFrame`, `mobilePosterFrame` (overridable via config
  `heroDesktopVideoField`, `heroMobileVideoField`, `heroDesktopPosterField`,
  `heroMobilePosterField`). The starter reuses `videoAsset` / its poster field
  with handle overrides; the guard uses `FieldLayout::getFieldByHandle()`, which
  resolves a *handle-overridden* layout field by its override handle (Craft 5:
  `CustomField::setField()` sets the cloned field's `handle` to the override,
  and `getFieldByHandle()` indexes those clones) — so the new handle is found
  and the original is not. It ignores element conditions. Null layout ⇒ assume
  present, and the download decision and the field writes use the same
  `$hasHandle` probe so `heroStyle: video` never lacks its asset.
- Video-capable layout = has `desktopVideo` and `heroStyle` (non-flat shape).
- Files download via `ImageImportService::importFromField()` (images volume, page
  folder, key-idempotent). Each video gets the per-call `maxHeroVideoBytes` cap
  (default 50 MiB, non-positive ⇒ default), threaded as `$maxBytes` through
  `_importAsset()` → `_download()` — deliberately not a setter like
  `setMaxVideoBytes()` (the batched job chain would leak run state). Same 300 s
  timeout. Posters use the normal image path (uncapped beyond the 25 MiB image cap).
- Desktop Video is required. Unusable (layout lacks the handle, `desktop.asset`
  null, download failure/oversize) ⇒ `heroStyle` `textImage`, all four fields
  `[]`, ONE page warning naming the page (and the size when the wire asset
  carries `size`, else the cap). `_download()` returns null for oversize and
  failure alike, so the call site treats null as "fall back".
- Desktop OK ⇒ `heroStyle: video`, `desktopVideo` written. Mobile Video downloads
  independently; failure ⇒ `mobileVideo: []` plus one warning (video only) and
  the Desktop Video plays at every viewport. Poster frames are written whenever
  sent, even if their video failed; missing/failed poster ⇒ `[]`.
- `image` / `mobile_image` are still written as for `textImage` (used by the
  fallback; the starter hides them for the Video style). `media_mode` is ignored:
  `heroMediaMode` forced to `singleImage`, no carousel imports, also on fallback.
- Non-video styles write all four fields as `[]` when the layout has them, clearing
  stale picks (like the carousel arrays).
- 1.4.0 payloads (no `video`, no `video` style) behave as before.

**Mobile image has no desktop fallback here.** `mobileImage` is set only
when `fields.mobile_image` is present with a URL; if absent, the key simply
isn't written. This differs from text-and-media's `backgroundImage`
mediaType, which does fall back to the desktop image when no mobile image
is supplied — separate code paths, not one rule applied twice.

---

## DIFF-AWARE Matrix writes (`preserveBlockIdentity`)

Off by default (`config/contentiq.php`'s `'preserveBlockIdentity' => true`
opts a project in). Every prior sync recreated the entire `contentBlocks`
Matrix with `'new*'` keys on every save — cheap to reason about, but it
means Craft deletes and recreates every nested block element each time,
which cascades to destroy any editor **provisional draft** attached to an
unchanged block. This flag lets MatrixBuilder reuse an unchanged top-level
block's existing nested element id instead.

**Scope — top-level, non-grouped blocks only.** `_resolveTopLevelKey()`
emits the mapped element id (an int, from `contentiq_block_syncs`) as the
Matrix key only when the block has a stable payload `id` *and* a live
mapping row *and* that mapped id isn't already claimed by another block this
run (a bad map value or a same-run collision falls back to `'new{N}'` with a
warning — a wrong-id reuse is corruption, a missed-optimisation recreate is
merely safe). Inner/nested blocks always use `'new*'` — only the outer
element's identity is preserved. **Grouped blocks (text_and_media) always
recreate** — the grouping shape (which source blocks merged together) can
change between syncs, making group-level identity ambiguous; a wrong reuse
would corrupt an unrelated block, so a full recreate is the safe choice.

The mapping is loaded (`_loadBlockSyncMap`) before `MatrixBuilder::build()`
runs and recorded (`_recordBlockSyncMap`) after a successful save, by
zipping `build()`'s returned `blockKeyConsumption` (emitted key → payload
block id(s), in emission order) against the owner's saved top-level blocks
in the same order — Craft preserves Matrix key emission order. Recording is
bookkeeping only, wrapped in its own try/catch; a failure there cannot fail
the page.

**Why it defaults off**: this rewrites the core Matrix save path and cannot
be integration-tested outside a live Craft instance (no Craft runtime/test
harness here, only standalone pure-PHP scripts). Documented residual risk:
reuse does not verify the mapped element is still the same Craft entry
*type* the block would produce today (e.g. a block's type changed at the
same payload position between syncs) — no cheap way to check a live
element's type without an extra query per top-level block.

**Live-validation checklist — run on a real Craft instance before flipping
`preserveBlockIdentity` on for a project**, since none of this is
integration-tested:

- Unchanged block on re-sync keeps its element id **and** any editor
  provisional draft attached to it.
- Editing a block's content updates the same nested entry in place (no new
  row in `elements`/`entries`).
- Adding a new block gets a `'new*'` key this sync, and a real id recorded
  for the next one.
- Removing a block deletes it, and its `contentiq_block_syncs` row is
  pruned.
- A grouped `text_and_media` run round-trips correctly (still recreates
  every sync — confirm that's acceptable, not a regression).
- Reordering blocks in the payload re-syncs correctly (position isn't part
  of identity — only `id` is).
- Changing a block's type at the same payload position doesn't corrupt the
  previously-mapped element (the residual risk above) — confirm Craft
  either rejects the mismatched save cleanly, or that this scenario doesn't
  occur in practice for the project's content.

---

## CTA entry creation

Call-to-action blocks pass through MatrixBuilder as bare placeholders (see
"MatrixBuilder" above); `ImportService::_resolveCtaBlocks()` routes each one
by its ContentiQ `fields.source` label before either path below runs — see
"Source routing" below. `_resolveCtaEntry()` does the per-page work, creating/
updating a `callToActionEntry` in the `callsToAction` channel section and
patching its id into `chooseCallToAction` on the placeholder.

**Identity resolution has two tiers, not just title matching.** When both
`document.id` (the page) and the CTA block's own `id` are present — a
"stable identity" — resolution looks up `contentiq_cta_syncs` by
`(page_id, block_id)` first; a live mapped element wins outright. Only when
there's no stable identity (older exports predating block ids, or no
mapping row/a stale row whose element vanished) does it fall back to the
legacy title-only lookup — a match there is adopted and recorded into
`contentiq_cta_syncs` so the *next* sync resolves it by id instead.
`$claimedElementIds` (one set per page import) stops two stable-identity
blocks sharing a title (e.g. two blank "Call to Action" blocks) from both
adopting the first one's entry. Title/richText/buttons are extracted the
same way regardless of identity tier: title from the first heading node
(default `'Call to Action'`), richText from the non-button nodes, buttons
from `ctaButton` nodes in `fields.nodes` (falling back to a flat
`fields.buttons` array for legacy payloads). The title/content-mapping logic
itself (`_extractCtaTitle()`/`_buildCtaContentValues()`) is shared with the
global path below rather than duplicated.

**A page-scoped CTA never writes the shared global entry.** Both the
`contentiq_cta_syncs` lookup and the title-fallback query exclude the
current global CTA entry id (`ImportService::_getGlobalCtaEntryId()`,
memoised per run) — a mapping row pointing at it is treated as poisoned and
ignored, so the page gets its own entry instead. The global entry is only
ever written by `_resolveGlobalCtaEntry()`, for the first `'global'`-source
block of a run (see below).

### Shared Call to Action entries (1.45.0, export schema 1.9.0)

One `callsToAction` entry can serve many pages. Identity lives in its OWN table,
`contentiq_shared_cta_syncs (shared_id unique, entry_id)`, never in
`contentiq_cta_syncs`; frozen wire contract: `tests/fixtures/shared-cta-contract.json`.

- **Capability.** Every pull GET sends `X-ContentiQ-Capabilities: shared-cta`
  (header only). Without it ContentIQ sends no Call to Action pages and hosts carry content.
- **The CTA page** (`document.content_type: "calls_to_action"`) is the ONLY writer that updates
  the entry. `importPage()` dispatches it ahead of `getContentTypeRoute()`/Mappings
  (`_importSharedCtaPage()`); it is never offered under Mappings, has no URL/SEO/structure
  position/redirect, and the entry title follows the page title. It locks like a page (its
  `contentiq_entry_syncs` row; missing row ⇒ locked). `SyncPlanner` puts CTA pages first in a run.
- **The CTA page's images.** It prepares its own image target before resolving anything (if that
  fails and the payload has no image, the page still imports, with no target and no tidy). Its sync
  never moves a file Craft already has, locked (`importPageAssetsOnly()`) or not: a host's
  `assets[]` also lists the files it carries, so under `'sitemap'` the host files them in its own
  folder. A file Craft doesn't have is downloaded into the base asset folder; on a locked page
  (the only time `assets[]` are filed) into its ContentiQ folder inside it. A new file can instead
  go to `New files` when a locked gallery blocks the base folder (a locked page's ContentiQ-folder
  file goes to the base folder first, if that is free). On a host page's own sync, a new copy can
  go to a gallery folder that holds the old replaced copy. An image in the payload that
  doesn't arrive leaves the entry's field as it was, with a warning; only an absent image clears it.
  The one move left: an old copy of a replaced file leaves a folder that an unlocked gallery shows,
  if this page's new copy lands in that folder (docs/assets.md).
  Entries left without an image before 1.47.1: unlock them and sync those CTA pages again (syncing
  only a host page doesn't restore them).
- **A host block** with `fields.shared_id` relates the page's `callToAction` Matrix block's
  `chooseCallToAction` to the entry. Create-if-missing ONLY (never an update): carried content
  creates a missing entry (with an UNLOCKED sync row so the CTA page's own sync can overwrite
  that fallback copy: it stays unlocked until the CTA page's first sync, which overwrites and locks it, so a CMS edit made in between is lost); a link-only host (empty nodes/buttons/images) whose entry is missing warns
  and the block is omitted (G7). A block that becomes shared deletes its stale
  `(page_id, block_id)` row (the old per-page entry is orphaned). Shared entry ids are excluded
  from the per-page mapped lookup and title fallback, and `_resolveGlobalCtaEntry()` never
  overwrites a shared entry sitting in the slot. One lookup/write per run (`_sharedCtaMemo`).
- **Variable text** goes to the block's plain-text `ctaVariableValue` / `ctaVariableSource`
  (both rewritten every sync). Skipped with one warning if the starter's project config isn't applied.
- **Global slot (G1).** `source: "global"` + `shared_id` relates `globalContent.globalChooseCallToAction`
  and writes `globalCtaVariableValue` / `globalCtaVariableSource`. First wins (a later global host,
  even with another `shared_id`, is discarded, though its own entry is still create-if-missing).
  The existing globals-consent lock applies to overwriting an already-chosen slot.
- **Chip.** The `ctaVariable` mark renders as `<span class="cta-variable">…</span>`; the starter's
  templates swap its text for the variable value. Unknown marks still render as plain text.
- **Chip in a button label (1.47.0, schema 1.11.0).** `buttons[].label_content` (runs, chip marked
  `ctaVariable`) is written as a JSON string to the plain-text `labelContent` field on the `actionButton` row,
  on BOTH button paths in `_buildCtaContentValues()` (the `ctaButton`-node loop and `_buildActionButtons()`), via
  `_labelContentFields()`; `''` when the label has no chip. `label` still goes to the Hyper link text. Field
  missing on the entry type: nothing written, one warning per run. The starter's `callToAction.twig` swaps the
  chip for the host's value only when the runs' joined text equals the label.
- **Dry run** goes through the same `_resolveSharedHostBlock()` / `_resolveSharedGlobalCta()` with
  writes gated (`_resolveCtaBlocks($dryRun)`), so it reports the same decisions as a real run
  (relate / would create / dangling omit + warning / global first-wins discard) in
  `$result['sharedCtaDecisions']`, tracking would-create ids and the slot claim in dry-run-only state.
  Per-page blocks are still not resolved on a dry run.

### Testimonials page entries (1.46.0, export schema 1.10.0)

A page in ContentiQ's Testimonials collection (`document.content_type: "testimonials"`) is ONE entry in the
`testimonials` section / `testimonial` entry type. It has NO table of its own: identity is `document.id` via
`contentiq_entry_syncs.contentiq_page_id`, and the entry locks like a page. Frozen wire contract:
`tests/fixtures/testimonials-contract.json` (a byte-identical copy of ContentiQ's, checked by checksum). Pure rules
in `helpers/Testimonials.php`.

- **Capability.** `ContentIQApiService::capabilities()` (`shared-cta, testimonials`, plus `cta-button-variable` when the `actionButton` entry type has `labelContent`) is the one list; every pull GET
  (service + widget fetch) sends it. Without `testimonials` ContentiQ sends no testimonial entries.
- **Fixed route.** `importPage()` dispatches it (`_importTestimonialPage()`) ahead of `getContentTypeRoute()`/Mappings,
  so a `testimonials` Mappings row never applies and `_importCollectionChild()` is never reached.
  `findExistingEntry()` keeps step 0 (page id) and pins the slug fallback to the `testimonials` section.
- **Adoption.** An entry the old generic collection import wrote for the same page id is updated in place. If it sits in
  a section other than `testimonials` the page is skipped with a warning (result `skipped`, `entryId` null so ack and
  auto-lock never touch it). The normal lock applies (missing sync row ⇒ locked).
- **Fields.** `quote` is a CKEditor field: the plain text is HTML-escaped, a blank line becomes `<p>`, a single newline
  `<br>`. `customerName` is always written (`''` allowed). `starRating` is the Dropdown value `'1'`..`'5'`; a NEW entry with
  no rating gets `''` (the blank option) explicitly, an UPDATE with no rating leaves the stored value alone (never nulled).
  Handles missing from the layout are skipped with the usual "not found on entry type" warning.
- **Status / order.** Status is left as `_importCollectionChild()` leaves it (new = section default, existing untouched);
  nothing sets an order (channel, newest first).
- **Listing.** A `collection_listing` block whose `collection` is `testimonials` becomes the outer `testimonials` block
  (`testimonials_listing` in `defaults.php`, swapped in by `MatrixBuilder::build()`): `richText` from `nodes` through the
  placeholder-dropping transform, `limit` ignored, no "unknown collection" warning. A site whose `testimonials` entry type
  has no `richText` keeps the generic Collection Listing.
- **`skipped_pages`.** The batch envelope's `skipped_pages` (Ready testimonials with a blank Quote/title) becomes
  warnings: `SyncPlanner` puts the lines in the run state (`skippedTestimonials`), the report step shows them as one
  "Testimonials not imported" entry, the console `import` prints them. Never imported, never acknowledged.
- **Touchpoints.** Wherever a Call to Action page is special-cased there is a testimonial twin: `ImportPagesJob` (section
  label, slug map in both places), `SyncPlanner` (slug never a page-slug duplicate), `CpController` (Sync screen section +
  group), console `ImportController` (slug map, structure). Testimonials never reorder `ctaFirst()`.
- **Released 1.44.0 meeting a testimonial.** `--file` on a testimonials entry: unmapped → "has no mapping";
  mapped + locked → skipped; mapped + unlocked or new → blanks the mapped `contentField` or creates an empty entry.
  Agency downloads that contain Testimonials need this plugin.

### Source routing (`fields.source`: `'page'` | `'global'`)

Every ContentiQ `call_to_action` block carries `fields.source`, which an
absent key defaults to `'global'` — ContentiQ's own default
(`app/Support/ProseMirrorBlockBuilder.php::serialiseCta()`), mirrored
verbatim by the pure `ImportService::_ctaSource()` classifier rather than
re-decided. `_resolveCtaBlocks()` (shared by `importPage()` and
`_buildBlockFieldValues()` — see [import-pipeline.md](import-pipeline.md), so
every entry point routes identically) walks the built `matrixData` and splits
on this label:

- **`'page'`** — exactly the pre-existing behaviour described above: an
  inline `callToAction` Matrix block relating to a per-page entry, tracked in
  `contentiq_cta_syncs`.
- **`'global'`** — no inline Matrix block at all. The placeholder (and its
  `blockKeyConsumption` entry, so `preserveBlockIdentity`'s
  `_recordBlockSyncMap()` zip stays aligned — see its docblock) is dropped
  from `matrixData` before the page saves. `_resolveGlobalCtaEntry()` writes
  the single SHARED `callToActionEntry` and relates it on the `globalContent`
  global set's `globalChooseCallToAction` field (handles:
  `config['globalContentSet']`/`config['globalChooseCtaField']`) — gated on
  globals consent, see [globals.md](globals.md). Identity is **not**
  `contentiq_cta_syncs` (that table means per-page ownership) —
  `globalChooseCallToAction`'s current relation is read fresh on the first
  call of the run: a live related entry is updated in place (title included,
  unlike the page path's update branch, which never renames an
  already-matched entry); no relation creates a new entry (same construction
  as the page path) and relates it. Two `'global'`-labelled CTA blocks in one
  run therefore resolve to **one** entry — but per product ruling, the
  **first** `'global'` block that saves the entry (or hits a run-invariant
  config warning) claims the run; a block whose own save fails does not,
  so the next one gets its turn. Once claimed, every subsequent one is
  discarded (no save, no warning), tracked via
  `ImportService::$_globalCtaResolvedThisRun` (reset per run by
  `beginRun()`). The page-level `callToAction.showGlobalCallToAction`
  linkage below still applies normally to pages whose CTA block was
  discarded.

**The `callToAction.showGlobalCallToAction` lightswitch is a single
per-page decision** (handles: `config['footerCtaField']`/
`config['footerCtaShowGlobalField']`, default
`callToAction`/`showGlobalCallToAction`), made once `_resolveCtaBlocks()`
has classified every CTA block on the page — it's an aggregate over the whole
page, not a property of any one block, and follows this table:

| CTA blocks on the page this run                                | Lightswitch |
|------------------------------------------------------------------|-------------|
| ≥1 `'global'`-source (any `'page'`-source blocks alongside don't change it) | **ON** (`true`) — global wins when both are present |
| 0 `'global'`-source, ≥1 `'page'`-source                          | **OFF** (`false`) — the page supplies its own CTA, so the shared footer one is disabled |
| none at all                                                       | **untouched** — absent payload data never deletes |

`_buildFooterGlobalCtaField()` writes the resolved value — read-modify-write
is free (Craft's own `ContentBlock::_createContentBlockFromSerializedData()`
fetches the entry's existing nested content-block and only overwrites handles
present in the `'fields'` array, so `callToActionLayout` and every other
sibling field is left untouched — only `showGlobalCallToAction` is ever
included). Defensively probes both the outer field and its own nested field
layout before writing (mirrors `_buildHeroInnerFields()`'s `heroStyle` guard
— an unrecognised handle inside a `ContentBlock`'s nested `'fields'` array
throws `yii\base\UnknownPropertyException`, which Craft's save path does
**not** catch): either layer missing skips the write, never a crash — but the
warning is asymmetric. Turning the switch **ON** and finding no field to turn
on is worth a per-page warning (content that should route to the footer
silently can't). Turning it **OFF** and finding no field is **silent** —
there's nothing to disable, and collection children (case studies/team)
routinely carry `'page'`-source CTA blocks with no `callToAction` field
at all; warning on every one of them would be spam, not signal.

A `routingNotes` line records the routing on the page's result row either way:
`'Call to Action → global footer CTA'` once per `'global'`-source block
resolved (inside the loop, alongside the entry write), `'Page CTA → global
footer CTA disabled'` once when the aggregate decision lands OFF (after the
loop, since it's a page-level decision). Both notes are `routingNotes`-only,
deliberately **not** `blockNotes` and **not** `warnings`. Never `blockNotes`:
that key holds only ContentIQ's own payload-authored `block.notes` text, and
`FinaliseRunJob`'s `lock` step (the pipeline's post-import auto-lock step —
see [import-pipeline.md](import-pipeline.md#the-job-chain--phase-by-phase))
/ `CpController::actionWidgetSync()` persist it verbatim into
`contentiq_entry_syncs.notes` — the "ContentIQ
Notes" field the entry sidebar widget displays — which must never contain
plugin-generated text. `routingNotes` is a separate, same-shape (`"\n\n"`-joined
string) result key that nothing persists — it exists only in the run's result
JSON. Never `warnings` either — routing is expected behaviour, not an
actionable problem, and `warnings` drives run/page status (any non-empty
`warnings` flips the run to `warnings`); since absent `fields.source` defaults
to `'global'`, pushing the ON note into `warnings` too would stamp nearly
every legacy sync as warning-laden. `result.twig` and `sync-result.twig` both
render `routingNotes` (alongside `blockNotes`) as a neutral info line on each
page's row (muted styling, separate from `.warning`), so the routing is still
visible on every screen without ever reaching the persisted notes column.

---

## SEOmatic and Hyper — field shapes worth knowing

**SEOmatic.** A single `SeoSettings` field (handle from `config['seoField']`,
default `'seo'`) — not one Craft field per meta tag.
`ImportService::_resolveSeoFields()` writes plain strings into
`metaGlobalVars` (`seoTitle`, `seoDescription`, `ogTitle`, `ogDescription`,
`canonicalUrl`) and source flags/asset ids into `metaBundleSettings`. SEO is
only built and merged when the payload carries a `seo` key — absent means
"leave whatever the editor already set alone," never blanked. `og_image` is
imported once and registered into **both** `seoImageIds` and `ogImageIds` —
ContentiQ exports one OG image, SEOmatic wants it in two slots.

**Hyper link fields.** Every action button (hero, FAQ, price list,
text-and-media, cards, CTA) writes the same Verbb Hyper shape (`type:
'verbb\hyper\links\Url'`, `handle: 'default-verbb-hyper-links-url'`,
`linkValue`, `linkText`, `linkClass: 'btn btn-primary'`, `newWindow`),
built by the shared `LinkHelper::hyperUrlLink()` (`src/helpers/LinkHelper.php`).
`linkValue` is funnelled through `LinkHelper::hyperInertUrl()`, which collapses
every "no real destination yet" marker — `null`, `''`, `'#'`, a bare
`'https://'`/`'http://'` scheme, or anything `UrlSafety::safeHref()` would
itself neuter (disallowed schemes like `javascript:`) — to a single
`'https://'` placeholder Hyper accepts, rather than rejecting `'#'` outright
or carrying a stored-XSS payload through. `newWindow` is written from the
button's `target` (`LinkHelper::opensInNewWindow()` — true for `'_blank'`,
case-insensitive/trimmed, or boolean `true`; false otherwise, always emitted
so a re-sync can clear a previously set flag).

**Eyebrow (schema 1.8.0).** ContentiQ's `eyebrow` text style is a whole paragraph
directly above a heading, and lands in Craft as `<p><span class="eyebrows">…</span></p>`
(plural class; the starter's CKEditor "Eyebrows" style). Two wire shapes:
an inline `{"type":"eyebrow"}` mark on text runs (`NodesRenderer::_renderParagraphInline()`, used by BOTH paragraph paths: `render()`/`renderSegmented()` via `_renderParagraph()` for page text and body-text blocks, and `renderDocument()` via `_renderDocNode()` for collection children: ContentiQ marks every run, so when all
text runs of a paragraph carry it, ONE span wraps the whole line with other marks
inside; partial coverage falls back to per-run `_wrapMark()` wrapping), and, for the hero only, a plain-text top-level
`fields.eyebrow` (NOT included in `body`). `_buildHeroInnerFields()` renders it,
HTML-escaped, immediately before the `<hN>` in the SAME field as the heading
(`heading` in the ContentBlock shape, `heroTitle` flat; the starter's Page Heading
(H1) CKEditor field, whose config has the Eyebrows style). Empty or blank ⇒ output
identical to before. With an eyebrow but no (or an empty) heading, the eyebrow paragraph is emitted alone in the heading field. The importer does not read or gate on the export schema
version, so no version check changed. The target CKEditor config must carry the
Eyebrows style or CKEditor strips the class on the next CP save.

**Asset links (schema 1.7.0).** A button, or a rich-text `link` mark, may carry
`asset` (a ContentiQ storage key). `NodesRenderer` holds the page's key → Craft
asset id map (`setAssetKeys()`, filled by `ImportService` from
`_importPageAssets()`; `assetIdForKey()` reads it) and every render path reads
it, so a link resolves the same in a body, list, table, `details` or Matrix
block. A resolved link mark / inline button gets `href="{asset:ID:url}"`,
deliberately NOT passed through `UrlSafety::safeHref()` (it is a Craft
reference tag built from an int, not input). Unresolved (unknown key, failed
import, dry run): fall back to `href`, else plain text with no anchor. Action
buttons go through `LinkHelper::hyperButtonLink()`: a resolved asset writes
`verbb\hyper\links\Asset` (`handle: 'default-verbb-hyper-links-asset'`,
`linkValue: [<asset id>]` — the one-item list Hyper's `ElementLink::setAttributes()`
normalises to; verified in verbb/hyper 3.0.6 `src/base/ElementLink.php`),
otherwise the Url link above. The raw `renderDocument()` path has no
`ctaButton` arm, so a raw-path button is still dropped as before.

**Url links written here don't stay Url links.** When the value ContentiQ
sent was a root-relative page path (not the inert placeholder above), pass 3
(the link sweep — [import-pipeline.md](import-pipeline.md#pass-3--link-sweep))
upgrades it from a Hyper `Url` link to an `Entry` link once its target page
has a Craft entry, after the whole run's pages are written. This applies to
every button mapping in this doc that goes through `LinkHelper::hyperInertUrl()`
— hero, FAQ, price list, text-and-media, cards' `cardLink`, CTA — not a
separate mechanic per block type.

---

## Setting field values — data shapes and exploring a target project

**Matrix field-value data shapes.** Every write in this plugin goes through
Craft's own nested Matrix save format (`setFieldValue($handle, [...])` then
`saveElement($entry, false)`) — the same rules apply everywhere a mapping
produces a value: a key must be `'new{N}'` or an int (see "Matrix key
format" above); an Assets field value is `[int]` — never a bare int or
string, and `[]` clears the field; a CKEditor field value is an HTML
string; there's no nesting depth limit, since Craft's own
`afterElementPropagate` chain is recursive.

**Common field types and the shape `setFieldValue()` expects:**

| Field type | Craft class | Data shape |
|---|---|---|
| CKEditor | `craft\ckeditor\Field` | HTML string |
| Assets | `craft\fields\Assets` | `[int]` array of asset IDs |
| Entries | `craft\fields\Entries` | `[int]` array of entry IDs |
| Matrix | `craft\fields\Matrix` | `['new1' => ['type' => '...', 'fields' => [...]]]` |
| Dropdown | `craft\fields\Dropdown` | string matching one of `options[].value` |
| Lightswitch | `craft\fields\Lightswitch` | `true` / `false` |
| Hyper | `verbb\hyper\fields\HyperField` | array of link objects (see above) |
| ColourSwatches | (colour swatches plugin) | left at its default — this importer never sets colours |

**Exploring a target Craft project's field layout.** Adding or debugging a
block mapping means finding out what Craft field a given handle actually
is in the *target* project — its `config/project/` YAML is the source of
truth, not this plugin's own code:

- `config/project/fields/{handle}--{uid}.yaml` — field definitions
  (`type:` is the Craft field class; `settings.options[]` for a Dropdown's
  values).
- `config/project/entryTypes/{handle}--{uid}.yaml` — an entry type's field
  layout lives under `fieldLayouts.{uid}.tabs[].elements[]`; each
  `CustomField` element's `fieldUid` cross-references a file under
  `fields/`, and its own `handle`/`label` (if not `null`) overrides the
  field's native handle/label for that entry type only — the same field can
  appear under different handles on different entry types.
- `config/project/sections/{handle}--{uid}.yaml` — lists the entry type
  UIDs a section allows.
- A Matrix field's own YAML lists its allowed entry types under
  `settings.entryTypes[]`.

Practical order: start from the Twig template
(`templates/_content-blocks/{blockType}.twig`) to see what handles the
front end actually expects, find the entry type YAML, follow `fieldUid`
into `fields/` for each handle's type, and — if an entry of that type
already exists — query `elements_sites.content` directly to confirm the
stored shape matches what you expect (Matrix data lives in the *owned*
elements, not the owner's own `content` column; join through
`elements_owners`).

---

## Related docs

- [README.md](README.md) — plugin overview and where this fits.
- [integration.md](integration.md) — how a ContentiQ export reaches this
  plugin (API sync, CLI import, CP upload) before block mapping runs.
- [import-pipeline.md](import-pipeline.md) — the page-level pipeline this
  doc's builders are called from: entry resolution, collection children,
  the empty-matrix guard, transactions.
- [globals.md](globals.md) — the separate, non-per-page globals import
  (offices, company info) this doc's block mapping has no part in — except
  the `'global'`-source CTA path above, which shares its consent gate.
- [assets.md](assets.md) — `ImageImportService`, consumed by every `image`/
  `images` handler in this doc.
- [cp-and-widget.md](cp-and-widget.md) — the sidebar sync widget and CP
  screens that trigger the pipeline this doc describes.
