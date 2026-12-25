# Changelog

Earlier history lives in the [GitHub releases](https://github.com/MatrixCreate/contentiq-craft-import/releases).

## 1.47.1 - 2026-12-25

### Fixed

- Syncing a Call to Action page could leave its entry without its image or background image, including one it already had. This happened since 1.45.0. It hit on an entry’s first sync, or when the entry was unlocked and synced again, if nothing had set up images earlier in the same sync (Call to Action pages are synced first, so this was usual).
- An image that can’t be imported now leaves the entry’s image as it was, and the report says so. The image is only cleared when ContentiQ has none.
- A Call to Action page’s sync now uses a file Craft already has where it is, and never moves it, including when the page is locked. A new one is downloaded into the asset folder (on a locked page, into its ContentiQ folder inside it, as before).

### Notes

- To repair: in Craft, find Call to Action entries with no image or background image that have one in ContentiQ, unlock them, and sync those Call to Action pages again. Syncing only the page that uses a Call to Action doesn’t restore them. Syncing replaces the whole entry with ContentiQ’s version, so edits made to it in Craft are lost.
- No migration and no new setting.
- Updating from 1.44.0 or earlier also brings in 1.45.0 to 1.47.0: run `craft up`, and check their notes for the sections they need.
- A Call to Action page with an image now fails, with a message, on a site whose `assetVolume` setting names a volume that doesn’t exist. Before, it synced without the image.

## 1.47.0 - 2026-12-17

### Added

- A "varies by page" word inside a Call to Action button's label (the chip in ContentiQ) now arrives with the button. The button keeps its example label as its text, and the runs that make up the label (with the chip marked) are stored on the button's new `labelContent` field. The starter's template swaps the chip for the page's own value, the same way it does for the chip in the text. Handles ContentiQ's 1.11.0 export.
- Every pull now also says it understands this (`X-ContentiQ-Capabilities: shared-cta, testimonials, cta-button-variable`), but only when the site's button entry type has the `labelContent` field. A site without it keeps the old behaviour: ContentiQ adds a warning for such a button and the example label is used.

### Notes

- Needs the starter's project config: a `labelContent` Plain Text field on the `actionButton` entry type. Without it, a button that carries a chip is reported once per sync as a warning and imports with its example label.
- A button with no chip has `labelContent` cleared on every sync. If someone changes a button's label in Craft, the template uses the label they typed, not the stored runs.
- Buttons in the hero and other blocks are unchanged.
- No migration.

## 1.46.0 - 2026-12-17

### Added

- Testimonials. A Testimonials page in ContentiQ now arrives as ONE entry in Craft's Testimonials section: the Quote (as formatted text, with line breaks kept), the customer name and the star rating. Editing the page updates the same entry on the next sync; it locks after its first sync like any page and shows under its own "Testimonials" group on the Sync screen.
- A page with a Testimonials Listing now becomes the starter's Testimonials block (your own intro text kept, the "[Testimonials Listing]" marker dropped) instead of a Collection Listing. A site without a Testimonials block keeps the Collection Listing.
- Testimonials ContentiQ held back because the Quote or title is empty are listed in the sync report as warnings. They are never imported or acknowledged.
- Every pull now also says it understands Testimonials (`X-ContentiQ-Capabilities: shared-cta, testimonials`). Handles ContentiQ's 1.10.0 export.

### Notes

- Testimonials ContentiQ already sent as ordinary collection entries are adopted by page id: the same entry is updated, never duplicated, and nothing is deleted. If that entry sits in a section other than Testimonials it is skipped with a warning.
- An adopted entry is locked until you unlock it on the Sync screen, so its first sync reports "Skipped — entry is locked".
- A rating removed in ContentiQ leaves the stored rating alone. A new entry with no rating gets the blank option.
- Needs the starter's project config: a `starRating` Dropdown field (options 1-5 plus a blank first option) on the Testimonial entry type. The starter's template reads it as a Dropdown (`starRating.value`), so a differently-typed field will not show stars. Without the field the testimonial's page report warns that `starRating` was not found, once per page: on every create, and on an update only when ContentiQ sends a rating. The quote and name still import.
- The sidebar "Sync from ContentiQ" button now stops cleanly when nothing was written for the entry (a locked page, a Testimonial sitting in another section): it shows the reason and does not re-lock the entry or tell ContentiQ the page was imported.
- Testimonials are in Craft's newest-first order, not ContentiQ's page order.
- No migration.

## 1.45.0 - 2026-12-17

### Added

- Shared Call to Actions. A Call to Action page in ContentiQ now arrives as ONE entry in Craft's Calls to Action section, and every page that links to it points at that same entry. Editing the Call to Action page updates it everywhere on the next sync.
- A "varies by page" word or phrase in a Call to Action (the chip in ContentiQ) arrives as `<span class="cta-variable">`. Each linking page stores its own value for it (`ctaVariableValue`, or `ctaVariableSource` set to the page title), and a card in the site-wide slot stores it on the global set (`globalCtaVariableValue` / `globalCtaVariableSource`). The starter's templates swap the span's text for that value.
- Call to Action pages are synced first in a run, are locked after their first sync like any page, and show under their own "Calls to Action" group on the Sync screen. They are never offered under Mappings.
- Every pull now says it understands shared Call to Actions (`X-ContentiQ-Capabilities: shared-cta`). Handles ContentiQ's 1.9.0 export.

### Notes

- Needs the starter's project config: `ctaVariableValue` and `ctaVariableSource` on the `callToAction` block, and `globalCtaVariableValue` / `globalCtaVariableSource` on the Global Content set. Without them the link still works and the page report warns once.
- A page's block that becomes a shared Call to Action leaves its old per-page entry behind, unused. Delete it by hand if you want it gone.
- A page that links to a Call to Action that was exported before but isn't in Craft yet (a fresh site) leaves that block out and warns. Sync the Calls to Action page first.
- A fallback entry created by a linking page (when the Call to Action page hasn't synced yet) stays UNLOCKED until that Call to Action page's first sync, which then overwrites it with the page's content and locks it. A CMS edit made to the fallback in between is overwritten.
- Run the plugin migration (adds `contentiq_shared_cta_syncs`).

## 1.44.0 - 2026-12-16

### Added

- The new ContentiQ "eyebrow" text style comes through to Craft. A line marked as an eyebrow in body text becomes the starter's Eyebrows style (`<span class="eyebrows">`).
- A hero's eyebrow line is placed directly above the hero heading, in the same heading field.
- Handles ContentiQ's 1.8.0 export.

### Notes

- The Craft CKEditor config for the field needs the Eyebrows style, or Craft drops it on the next save. The starter's content and article configs now have it.

## 1.43.0 - 2026-12-03

### Added

- Links to files now survive the import. When an editor in ContentiQ links text or a button to a file in the project (a PDF, say), the link now points at that file in Craft's Assets, so it keeps working after the old address is gone. A file link with no web address at all used to land as a dead link; it is now a proper link.
- Buttons that point at a file become a Craft asset link (a Hyper "Asset" link) instead of a web address. Buttons without a file are unchanged.
- Files a page links to are brought into Craft if they are missing, and are never moved. A file already in Craft stays exactly where it is, even if another page files it elsewhere. They land in the Documents volume (images in the images volume).
- Handles ContentiQ's 1.7.0 export (file links and linked files).

### Notes

- If a linked file can't be imported (or on a dry run), the link falls back to its original address; with no address, only the text is kept. Nothing is left as an empty link.
- Release the importer before ContentiQ starts sending file links: older importers leave a file link with no address as a dead link.

## 1.42.0 - 2026-12-02

### Added

- Tables in collection page bodies (and Body Text ranges) now reach Craft instead of being dropped. Header rows, merged cells (colspan/rowspan), and lists or several paragraphs inside a cell all carry over.
- Collapsible sections (`details`) in those bodies now reach Craft as `<details><summary>`. A section with no heading text keeps its body and drops the empty wrapper.
- Tables and collapsible sections inside quotes and list items are kept too.

### Notes

- The starter's article body and content fields now allow collapsible sections. A site without the starter's accordion module has them stripped when the page is saved, leaving the heading text followed by the paragraphs. A site whose field lacks the matching CKEditor allow-list loses them the first time the entry is opened and saved in the control panel. Existing sites need that field change made by hand (see craft-starter's AGENTS.md).

## 1.41.0 - 2026-11-06

### Added

- Multi-button cards (export schema 1.6.0): a standalone card with 2 or more buttons writes all of them, in order, to the card's `actionButtons` Matrix; with 0 or 1 button `actionButtons` is written as `[]` (clears stale rows). `cardLink` is always the first button. Requires `actionButtons` in the `standaloneCard` layout; without it the page report warns once and the card stays first-only.
- Image Gallery: `ctaButton` nodes are lifted out of the richText into the block's `actionButtons` Matrix instead of inline `<a>` tags. A button written mid-flow moves to the bottom of the block. A layout without `actionButtons` keeps the inline anchors and warns once.
- Synced Card entries now get Card Title, so they can be saved in the CP: `cardTitle` (a required plain-text field on the starter's Card) is written with the same plain-text value as the entry title, only when the layout has the field.
- Children-mode fallback cards collect every button (previously only the last).

### Changed

- Visible change for sites on 1.40: a multi-button card's single link (`cardLink`) flips from the LAST button to the FIRST on the next sync of payloads from ContentiQ 1.6.0.
- Legacy nested `card` rows (`cardButtonLink`) remain first-only.

## 1.40.0 - 2026-11-06

### Added

- Hero video: `hero_style: video` (export schema 1.5.0), modelled on Royal Hotel — two videos and two poster frames. The wire `video` object is `{desktop, mobile}`, each the Text & Media video shape with `poster` populated. `desktop.asset` goes to `desktopVideo`, `mobile.asset` to `mobileVideo`, and the posters to `desktopPosterFrame` / `mobilePosterFrame`. Video files are imported into the images volume page folder (same path as the Text & Media `videoAsset`); posters use the normal image path. Readers key on `.asset`, so a mobile-poster-only hero (`mobile: {asset: null, poster}`) writes only `mobilePosterFrame`.
- `heroStyle` is written `video` when the Desktop Video imports. The hero image / mobile image are still written from `image` / `mobile_image` as before.
- `media_mode` is ignored for a video hero: `heroMediaMode` is forced to `singleImage` and no carousel images are imported.
- `maxHeroVideoBytes` config (default 50 MiB; non-positive falls back to the default) caps each hero video download independently, applied per call (no run-wide state), with the same 300 s timeout as other videos. `maxVideoBytes` is unchanged.
- `heroDesktopVideoField`, `heroMobileVideoField`, `heroDesktopPosterField`, `heroMobilePosterField` config keys (defaults `desktopVideo`, `mobileVideo`, `desktopPosterFrame`, `mobilePosterFrame`) for forks that named the fields differently.
- All four fields are cleared (`[]`) on every other hero style, and on the fallback, when the layout has them, so switching away from video leaves no stale pick.
- `tests/run-release-check.php` asserts `ContentIQImporter::VERSION` equals the top CHANGELOG entry.

### Fallback

- No usable Desktop Video — `video` null, `desktop.asset` null, oversize or failed download, or a layout without `desktopVideo` / `heroStyle` (older starter, flat hero shape) — imports the hero as `textImage` with all four fields cleared and one page-report warning naming the page. The sync never fails.
- A Mobile Video that fails or is oversize is dropped with one warning (video only); its Mobile Poster Frame is still written and the Desktop Video plays at every viewport. A failed poster is left empty with a warning.
- 1.4.0 payloads are unchanged.

### Fixed

- `ContentIQImporter::VERSION` now matches the release (it still read 1.38.0 at 1.39.0).

## 1.39.0 - 2026-10-26

### Added

- Text & Media `media_type` (`image` | `backgroundImage` | `video`) is read per inner block; absent `media_type` falls back to the legacy `layout: 'background'` rule.
- Text & Media video: `mediaType: video` with a nested `videoBlock` (written as `{fields: {…}}`, the shape Craft's ContentBlock reads; `videoSource` streaming | asset, `videoUrl`, `videoAsset`). Uploaded video files are imported into the images volume page folder. Missing starter handles raise a page-report warning and fall back to an empty image block; a failed video asset import raises a page-report warning.
- Text & Media video `poster` (either source) is written to `videoBlock.alternativePosterImage`; a missing handle raises a page-report warning.
- `maxVideoBytes` config (default 200 MiB) caps downloads of video files (chosen by file extension), with a 300 s download timeout; images and documents keep the 25 MiB cap and 30 s timeout.
- A failed video poster import raises a page-report warning.

## 1.38.0 - 2026-10-09

### Changed

- Inline (`detected`-mode) cards in a Cards block are now written as standalone entries in the Cards channel section (default section `cards`, entry type `standaloneCard`) and related from the `entryCards` block's `entries` field, instead of nested manual `card` Matrix rows. Configured by the new `standalone` key of the `cards` mapping in `defaults.php`.
- Standalone cards are idempotent across re-syncs: new `contentiq_card_syncs` table keyed on `(page_id, block_id, position)`; existing cards are updated in place, and cards beyond the new count (or belonging to a block that left the payload) are deleted.
- `cardsInThisBlock = 'automatic'` and `useChildPages = false` are only written when those fields exist on the `entryCards` entry type; missing `entries`, `richText`, `cardsInThisBlock` or `useChildPages` fields now raise a warning instead of being dropped silently.
- The children-mode prose fallback (parent page not found) writes standalone cards through the same writer.
- A single-page `pages`-mode selection now writes `entries => [page]` on the block instead of a nested `card` row with the non-existent `useEntryCardDetails` field. The template expands a single selected parent to its children.
- Card titles are plain text (tags stripped, entities decoded, whitespace collapsed, max 255 characters), falling back to `Card N`.
- Dry runs report planned card create/update/delete counts and write nothing.
- Plugin `schemaVersion` bumped to 1.5.0 so the new migration runs on update.

### Fallback

- Installs without a Cards section / `standaloneCard` entry type warn once per run and keep the previous nested manual card behaviour unchanged.

### Added

- `contentiq-importer/cards/migrate` console command: one-off, handle-driven migration of legacy manual (nested `card`) Entry Cards blocks into standalone Card entries related from the block's `entries` field (see docs/cards-migrate.md).
- `contentiq-importer/cards/prune-orphans` console command: soft-deletes enabled standalone cards that have no `contentiq_card_syncs` row and are not related from any live element, e.g. migrated cards superseded by a later re-sync (see docs/cards-migrate.md).

### Fixed

- Single-page `pages`-mode card selections no longer write to a non-existent `entry` field on the nested card (the card landed empty).
- Standalone cards created from the queue or console now get an author (the owner page's author, else the first admin), so they pass the Cards section's author requirement.
- `cardsInThisBlock` and `useChildPages` are written in every card mode only when the `entryCards` layout has them. Projects that have deleted the mode dropdown outright no longer fail with "Setting unknown property … cardsInThisBlock" on pages whose cards block is in `pages` or `children` mode, and no warning is raised for the absent fields.
