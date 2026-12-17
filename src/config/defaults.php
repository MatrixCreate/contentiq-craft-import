<?php

/**
 * ContentIQ — default block type mappings.
 *
 * Keys are ContentIQ JSON block type strings (exact, from export).
 * Values define the outer Craft Matrix block type and nested inner Matrix structure.
 *
 * Structure per mapping:
 *   outerType   — handle of the Craft contentBlocks entry type
 *   outerFields — fields set directly on the outer entry, keyed by ContentIQ source key:
 *                   [contentiqKey => [craftHandle, handlerType]]
 *   innerMatrix — nested Matrix field config:
 *                   outerField  — Matrix field handle on the outer entry type
 *                   innerType   — inner entry type handle
 *                   mode        — 'single' (one inner entry from block fields)
 *                               | 'repeated' (one inner entry per item in sourceKey array)
 *                               | 'grouped' (consecutive blocks of same type merge into one
 *                                            outer entry with one inner entry per block)
 *                   sourceKey   — (repeated only) ContentIQ field key holding the items array
 *                   fields      — inner entry field mapping: [contentiqKey => [craftHandle, handlerType]]
 *
 * Handler types:
 *   'nodes'           → nodes array → NodesRenderer → HTML string
 *   'mediaNodes'      → nodes array → richText HTML + actionButtons Matrix (ctaButtons lifted out)
 *   'textMediaMedia'  → whole inner block ('_block') → mediaType + image|desktop/mobileBackgroundImage
 *   'image'           → {key, url, alt} object → ImageImportService → asset ID array
 *   'heading'         → {level, text} object or plain string → <hN>text</hN> HTML
 *   'body'            → plain string → <p>text</p> HTML
 *   'layout'          → plain string → pass through as-is
 *   'textMediaLayout' → ContentIQ layout string → mapped to Craft dropdown value
 *   'tableHtml'       → rows array [{isHeader, cells}] → HTML <table> string
 *   'hyperButton'     → {label, url} object → Hyper link field array
 *   'buttonNodes'     → ContentNode[] → filters ctaButton nodes → actionButtons Matrix entries
 *   'faqNodes'        → ContentNode[] → splits at faq_items → richText/extraRichText/_faqItems
 *   'uspContent'      → entire block fields → {heading:{level,text}, items:[string]} → <hN>+<ul> HTML
 *   'collectionSection' → ContentIQ collection slug → Craft section handle (via content_types map;
 *                         unmapped slug stored raw + page warning)
 *   'gallerySource'   → 'images'|'folder' → Craft imageSource dropdown value ('images'|'folders')
 *   'assetFolder'     → raw ContentIQ folder name → resolved Craft folder UID string (or null);
 *                       requires assetFolderStrategy 'sitemap' — see docs/assets.md (Image Gallery)
 *
 * Special contentiqKey '_block':
 *   When the contentiqKey is '_block' (in outerFields OR innerMatrix.fields), the entire block
 *   fields array is passed to the handler instead of a single field value. Used where the output
 *   is derived from multiple source keys (e.g. USP combines heading+items; text_and_media's
 *   textMediaMedia derives mediaType and the image destination from the block's layout + image).
 *
 * Developer notes:
 *   'notes' is a block-level key (not inside 'fields') emitted by ContentIQ when the CSM
 *   adds a developer note to a block. It is read directly from $block['notes'] in
 *   ImportService and written to the contentiqNotes field on the outer entry, with the
 *   page-level document.notes PREPENDED (trim(page) . "\n\n" . block; either alone when the
 *   other is empty; field omitted when both are). It is NOT present in outerFields here
 *   because MatrixBuilder reads from $block['fields'] only.
 *
 * Blocks NOT in this mapping (handled or skipped elsewhere):
 *   hero          — imported separately into entry.hero Matrix field (not contentBlocks)
 *   call_to_action — handled separately; creates a callToActionEntry and relates it
 *   table         — no matching block type in this project
 *
 * Override any mapping in config/contentiq.php using the 'blockOverrides' key.
 * Overrides replace the entire block definition (not merged at field level).
 *
 * ---------------------------------------------------------------------------
 * 'textBlockNestedButtons' key (below) — NOT a block mapping either
 * ---------------------------------------------------------------------------
 * Config for the Text block's CTA buttons (see the 'text' mapping's
 * text_columns innerMatrix, and MatrixBuilder's text_columns branch):
 * when enabled, a run of ctaButton nodes in a Text block's richText (first
 * column or a textBlocks inner column) is lifted out of the CKEditor HTML
 * and written as a CKEditor nested entry of 'entryType' instead, whose
 * 'matrixField' Matrix field holds one 'blockEntryType' block per button,
 * each carrying a Hyper link on 'hyperField' — the same shape
 * MatrixBuilder::_buildActionButtonsMatrix() already builds for every other
 * button mapping in this file. See docs/block-mapping.md "Text blocks —
 * nested action buttons" for the two-phase save this requires and why
 * (CKEditor's HTML purifier strips any placeholder marker on save — a
 * nested entry's id must be real before it can appear in the HTML at all).
 * Overridden wholesale via 'blockOverrides' like everything else here.
 *
 * ---------------------------------------------------------------------------
 * Content types ('content_types' key, below)
 * ---------------------------------------------------------------------------
 * Maps ContentIQ content_type slugs (set on collection children) to the Craft
 * section / entry type / content field they import into. Collection children
 * carry a raw `content` (ProseMirror) field instead of a `blocks` array, which
 * is serialised to HTML and written to `contentField`.
 *
 * Per-slug keys:
 *   section      — Craft section handle
 *   entryType    — Craft entry type handle
 *   contentField — field the serialised ProseMirror HTML is written to
 *   headingField — (optional) field to receive the H1. When set, the first
 *                  level-1 heading is lifted out as plain text into this field
 *                  and removed from the body so it isn't rendered twice.
 *   blocksField  — (optional) Matrix field handle to receive `blocks[]` when
 *                  the collection child carries it (ContentIQ's wire contract
 *                  is either `blocks` or `content`, never both). Defaults to
 *                  config['matrixField'] ('contentBlocks') when unset.
 *
 * These defaults match the Craft Starter. Override per-project in
 * config/contentiq.php under the 'content_types' key (per-slug replace).
 * A content_type with no matching entry here is logged and skipped (non-fatal).
 *
 * NOTE: 'content_types' is NOT a block mapping — MatrixBuilder excludes it.
 */

return [
    'text' => [
        'outerType'   => 'text',
        'outerFields' => [
            'columns' => ['columnLayout', 'layout'],
        ],
        'innerMatrix' => [
            'outerField' => 'textBlocks',
            'innerType'  => 'textBlock',
            'mode'       => 'text_columns',
            // The first column goes on the outer entry itself; only a second
            // column (twoColumns split at the first heading) becomes an inner
            // block. Dropped automatically on sites whose 'text' entry type
            // predates the field — see MatrixBuilder's text_columns branch.
            'firstColumnField' => 'richText',
            'fields'     => [
                'nodes' => ['richText', 'nodes'],
            ],
        ],
    ],

    // See the file header's "'textBlockNestedButtons' key" note above for
    // what each key controls. 'enabled' => false restores today's
    // behaviour byte-for-byte (CTA buttons render inline as <a class="btn
    // btn-primary not-prose"> — see NodesRenderer::_renderCtaButton()).
    'textBlockNestedButtons' => [
        'enabled'        => true,
        'entryType'      => 'actionButtons',
        'matrixField'    => 'actionButtons',
        'blockEntryType' => 'actionButton',
        'hyperField'     => 'actionButton',
    ],

    'text_and_media' => [
        'outerType'   => 'textAndMedia',
        'outerFields' => [
            'layout' => ['blockLayout', 'textMediaLayout'],
        ],
        'innerMatrix' => [
            'outerField' => 'textAndMediaBlocks',
            'innerType'  => 'textAndMediaBlock',
            'mode'       => 'grouped',
            'fields'     => [
                // mediaNodes renders text to richText AND lifts ctaButton nodes
                // into the inner block's actionButtons Matrix (not raw <a> tags).
                'nodes'  => ['richText', 'mediaNodes'],
                // textMediaMedia receives the whole inner block (via '_block') so it
                // can set mediaType (image | backgroundImage | video) from the block's
                // media_type (legacy: layout) and route the media to the matching Craft fields.
                '_block' => ['mediaType', 'textMediaMedia'],
            ],
        ],
    ],

    'faq' => [
        'outerType'   => 'faq',
        'outerFields' => [
            // faqNodes splits nodes at faq_items boundary:
            //   before → richText, after → extraRichText, items → _faqItems
            'nodes' => ['richText', 'faqNodes'],
        ],
        'innerMatrix' => [
            'outerField' => 'accordionItems',
            'innerType'  => 'accordionItem',
            'mode'       => 'repeated',
            'sourceKey'         => 'items',       // legacy: flat array, older ContentIQ instances only
            'fallbackSourceKey' => '_faqItems',   // current: merged from fields.nodes' faq_items nodes
            'fields'     => [
                'question' => ['itemTitle',   'heading'],  // plain string → <h3>
                'answer'   => ['itemContent', 'body'],     // plain string → <p>
            ],
        ],
    ],

    'cards' => [
        'outerType'   => 'entryCards',
        'outerFields' => [
            'intro' => ['richText', 'nodes'],  // ContentNode[] → HTML above card grid
        ],
        // DEFAULT for inline (detected-mode) cards: each card becomes a
        // standalone entry in the `section` channel, related from the block's
        // `relationField`. Identity/pruning live in contentiq_card_syncs —
        // see docs/block-mapping.md "Cards block". Fields are
        // contentiqKey => [craftHandle, handlerType]; the handle 'title' is the
        // entry's native title (plain text, falls back to "Card N").
        // Omit this key (blockOverrides replaces the whole 'cards' block) to
        // keep the nested-Matrix behaviour.
        'standalone' => [
            'section'       => 'cards',
            'entryType'     => 'standaloneCard',
            'relationField' => 'entries',
            'fields'        => [
                'heading' => ['title',     'cardTitle'],  // {level,text} → plain-text native title
                'body'    => ['cardText',  'nodes'],      // ContentNode[] → HTML via NodesRenderer
                'image'   => ['cardImage', 'image'],
                'button'  => ['cardLink',  'cardLink'],   // {label,url,target} → Hyper Url link, or [] (first button; schema 1.6.0 sends button = buttons[0])
                // 2+ buttons → every button into the card's actionButtons Matrix;
                // 0/1 → [] (clears stale rows). Skipped with one warning when the
                // card layout has no actionButtons. See docs/block-mapping.md.
                'buttons' => ['actionButtons', 'cardButtons'],
            ],
        ],
        // LEGACY fallback: nested `card` Matrix rows (cardsInThisBlock =
        // 'manual'). Used only when the standalone section / entry type does
        // not exist on the install (or `standalone` is omitted), and by the
        // pass-2 children fallback on such installs.
        'innerMatrix' => [
            'outerField' => 'entryCards',
            'innerType'  => 'card',
            'mode'       => 'repeated',
            'sourceKey'  => 'cards',
            'fields'     => [
                'heading' => ['cardTitle',         'heading'],     // {level,text} → <hN>
                'body'    => ['cardText',          'nodes'],       // ContentNode[] → HTML via NodesRenderer
                'image'   => ['cardImage',         'image'],
                'button'  => ['cardLink', 'cardButtonLink'], // {label,url} → Hyper link field + showActionButton
            ],
        ],
    ],

    'price_list' => [
        'outerType'   => 'priceList',
        'outerFields' => [
            'nodes'     => ['richText',      'nodes'],       // intro nodes → CKEditor HTML
            'rows'      => ['priceList',     'tableHtml'],   // rows array → HTML <table>
            'postNodes' => ['actionButtons', 'buttonNodes'], // ctaButton nodes after table → actionButtons Matrix
        ],
        'innerMatrix' => null,
    ],

    'usp' => [
        'outerType'   => 'contentiqUsp',
        'outerFields' => [
            // '_block' passes the entire block fields to the handler.
            // USP API shape: {heading: {level, text}, items: [string, ...]}
            // Falls back to rendering a 'nodes' array if present instead.
            '_block' => ['richText', 'uspContent'],
        ],
        'innerMatrix' => null,
    ],

    'global' => [
        'outerType'   => 'contentiqGlobal',
        'outerFields' => [
            'nodes' => ['richText', 'nodes'],  // rendered as HTML into the shared richText CKEditor field
        ],
        'innerMatrix' => null,
    ],

    'custom' => [
        'outerType'   => 'contentiqCustom',
        'outerFields' => [
            'nodes'  => ['richText',        'nodes'],   // all content nodes → CKEditor HTML
            'images' => ['contentiqImages', 'images'],  // optional multiple assets (up to 10)
        ],
        'innerMatrix' => null,
    ],

    // Two modes, selected by the wire's 'source' key ('images' | 'folder'):
    //   'images' — 'images'/'nodes' populate the Craft images/richText
    //              fields; 'source'/'folder' still resolve (gallerySource →
    //              'images', assetFolder → null) but are otherwise inert.
    //   'folder' — 'images' is always [] on the wire; gallerySource → the
    //              Craft imageSource dropdown's 'folders' value, assetFolder
    //              → the resolved Craft folder UID (requires
    //              assetFolderStrategy 'sitemap' — see docs/assets.md, R9).
    'image_gallery' => [
        'outerType'   => 'imageGallery',
        'outerFields' => [
            'source' => ['imageSource', 'gallerySource'],
            'images' => ['images',      'images'],  // reuses the same handler as 'custom' — no cap
            'folder' => ['assetFolder', 'assetFolder'],
            // Intro/caption nodes → CKEditor HTML, minus bracketed gallery
            // placeholders like "[Image gallery]" — the rendered gallery takes
            // that space, so the placeholder text is dropped on import. Narrow
            // and block-scoped, exactly like collection_listing below.
            // ctaButton nodes are lifted out of the richText into the block's
            // actionButtons Matrix (mid-flow buttons move to the bottom).
            'nodes'  => ['richText',    'galleryNodes'],
        ],
        'innerMatrix' => null,
    ],

    'collection_listing' => [
        'outerType'   => 'collectionListing',
        'outerFields' => [
            // Intro nodes → CKEditor HTML, minus bracketed listing placeholders
            // like "[Blog Listing]" / "[Listing Grid]" — the rendered listing
            // takes that space, so the placeholder text is dropped on import.
            'nodes'      => ['richText', 'collectionListingNodes'],
            // collectionSection resolves the ContentIQ collection slug to a Craft
            // section handle via the content_types map. An unmapped slug is stored
            // raw and surfaces a page warning.
            'collection' => ['listingSection', 'collectionSection'],
        ],
        'innerMatrix' => null,
    ],

    // NOT a wire block type: the definition a `collection_listing` block takes
    // when its `collection` is `testimonials` (MatrixBuilder::build() swaps it
    // in). The listing becomes the starter's Testimonials block — it renders
    // every entry in the Testimonials section itself, so there is no section
    // to store; only the intro text carries over (same placeholder-dropping
    // transform as a Collection Listing). `limit` is not a field of this block
    // and is ignored. Overridable under 'blockOverrides' like any definition.
    'testimonials_listing' => [
        'outerType'   => 'testimonials',
        'outerFields' => [
            'nodes' => ['richText', 'collectionListingNodes'],
        ],
        'innerMatrix' => null,
    ],

    // Content type routing for collection children (see header note).
    // Keys are ContentiQ's default registry slugs; values map to the Craft
    // Starter's sections/entry types.
    // slug => [section, entryType, contentField]
    //
    // NOTE: there is deliberately no default 'offices' route — offices are now
    // fed by the globals import (GlobalsImportService), not collection children.
    // A project that still exports offices as a collection can add an explicit
    // 'offices' override in config/contentiq.php as a legacy escape hatch.
    'content_types' => [
        'blog' => [
            'section'      => 'articles',
            'entryType'    => 'article',
            'contentField' => 'articleContent',
            'headingField' => 'headline',  // H1 lifted out of the body into this field
        ],
        'blog_categories' => [
            'section'      => 'blogCategories',
            'entryType'    => 'blogCategory',
            'contentField' => 'body',
        ],
        // These two rows use the Craft Starter's real field/entry-type handles,
        // verified against config/project/entryTypes/caseStudy--*.yaml and
        // team--*.yaml. A site with different handles must override this slug
        // under 'content_types' in its own config/contentiq.php — the file
        // override always wins over these defaults (see _getContentTypesMap()).
        'case_studies' => [
            'section'      => 'caseStudies',
            'entryType'    => 'caseStudy',
            'contentField' => 'articleBody',
            // caseStudy shares the `headline` field with article (same field UID),
            // and caseStudy.twig renders it as the entry's <h1> exactly as
            // article.twig does. Without this the H1 stays in the body, and once
            // blocks own the page the stale headline is never cleared — the
            // duplicate-<h1> defect the blocks-present clearing rule exists to
            // prevent. The starter/groves/lucia already set this in their saved CP
            // mappings; the default was simply missing.
            'headingField' => 'headline',
        ],
        // `team` intentionally has no headingField — team.twig does not render
        // `headline`, and the team entry type does not carry that field.
        'team' => [
            'section'      => 'team',
            'entryType'    => 'team',
            'contentField' => 'bio',
        ],
    ],
];
