# EXT:docshots – screenshots of every content element variant

Generates all variants of the content elements of a TYPO3 13/14 instance, keeps them as
real records in a docshot instance and renders RST pages with Gherkin docshot instructions
for **frontend and backend (incl. tabs)** screenshots.

```
npx docshots init            # 0. playwright-docshots: docshots.config.ts, steps entry point (once)
typo3 docshots:init          # 0. TYPO3 side + bridge to playwright-docshots (once, idempotent)
typo3 docshots:sync          # 1. TCA → registry YAML (types + variants), manual texts preserved
(edit the YAML)              # 2. descriptions, titles, skip, strategy, fixed values, tabs …
typo3 docshots:materialize   # 3. pages + tt_content per variant, writes the lock file
typo3 docshots:rst           # 4. RST per content type with "..  docshot:" blocks
npx docshots test            # 5. playwright-docshots takes the screenshots
```

## Installation

```bash
composer require --dev fourviewture/docshots
vendor/bin/typo3 extension:setup
```

`fluid_styled_content` (or any renderer with `id="c{uid}"` anchors) is expected for the frontend
selector; it can be changed per type (`selector`) or globally (`defaults.selector`).

## 0. `docshots:init`

```bash
npx docshots init                                   # creates docshots.config.ts + steps/index.ts
vendor/bin/typo3 docshots:init --language=de        # add --pid=42 to reuse an existing page
```

Wires everything up, can be run again at any time (existing scripts/files only change with `--force`):

| Step | Result |
|---|---|
| Docshot root page | `--pid` / configured PID, else a hidden "Docshots" page below the first site root (`--parent`) |
| Backend user | admin user for the runner; password from `DOCSHOTS_BE_PASSWORD`, `.env` or generated. Users not created by docshots are never touched |
| Extension configuration | `pid`, `backendUser`, `labelLanguage`, `imageTemplate` (from `output` of docshots.config.ts), `siteBaseUrl` only if the site has no host (`DDEV_PRIMARY_URL`) |
| `.env` / `.gitignore` | `DOCSHOTS_BE_PASSWORD` in `.env`; `.env` and the lock file are ignored |
| Composer scripts | `<prefix>:sync`, `:materialize`, `:rst`, `:shots` (`npx docshots update`) and `<prefix>` = sync → materialize → rst. Prefix: existing docshots scripts, else `docshots` (`--script-prefix`) |
| Bridge | `typo3.steps.ts` next to the file calling `registerDocshotSteps()`; `sources.rst` is extended if it does not cover the RST output; viewport (`--viewport`, default `desktop`) and language are checked |

The npm package is not modified – the bridge only adds one sentence via the project's `Given`.

## Settings

| Setting | CLI option | Environment | Extension configuration |
|---|---|---|---|
| Backend user | `--be-user` | `DOCSHOTS_BE_USER` | `backendUser` (default `docshots`) |
| Backend password | `--be-password` | `DOCSHOTS_BE_PASSWORD` | `backendPassword` |
| Site base URL | `--base-url` | `DOCSHOTS_BASE_URL` | `siteBaseUrl` |
| PID | `--pid` | `DOCSHOTS_PID` | `pid` |

Precedence: CLI option > environment variable > extension configuration. Further options:
`--registry`, `--lock`, `--output`, `--image-template`, `--language`, `--backend-path`.

* **PID** – one page per content type is created below it; its page TSconfig
  (`TCEFORM.tt_content.*.removeItems/keepItems/addItems/altLabels/disabled`, `TCAdefaults`)
  is applied during discovery, so the docs show what editors actually see.
* **Site base URL** – only scheme, host and port. Frontend URLs are derived from the page id via the
  site router; the base URL replaces scheme/host (useful when the site base is `/` or the runner
  reaches the instance under another host, e.g. in Docker). Without a site the fallback is
  `<base>/index.php?id=<pid>`.
* **Password** – the lock file only contains `passwordEnv: DOCSHOTS_BE_PASSWORD`;
  `--write-password` stores the password itself (only for throwaway instances).

## 1. `docshots:sync`

```bash
vendor/bin/typo3 docshots:sync --pid=42 --language=de
vendor/bin/typo3 docshots:sync -t textmedia -t news_pi1 --dry-run
```

Reads every CType (and every `list_type` plugin on TYPO3 13, key `list:<plugin>`), the backend tabs
from `showitem` (palettes, `columnsOverrides`, `subtypes_addlist/excludelist`) and every field with a
finite value set: `select` (single, static items or `itemsProcFunc`), `radio`, single `check`,
and the same inside the FlexForm (`pi_flexform:<sheet>:<field>`, sheets become nested tabs).
Fields whose `displayCond` is not met are reset to their default, so no variant shows a setting
an editor could not set.

### Registry (`Build/Docshots/content-elements.yaml`)

```yaml
defaults:
  strategy: single          # none | single | pairwise | full
  maxVariants: 200
  backendTabs: auto         # auto | all | none | [index or label, …]
  excludeFields: [CType, colPos, hidden, …]
  sampleContent: {}         # applies to all types (see below)
contentTypes:
  textmedia:
    # generated
    type: CType
    ctype: textmedia
    label: Text & Medien
    tabs: [{index: 0, label: Allgemein, fields: […]}, …]
    variableFields:
      imageorient: {label: Position und Ausrichtung, tab: 1, default: '0', values: {…}, varied: true}
    # manual – never overwritten
    description: Für Fließtext mit Bildern oder Videos.
    strategy: single
    fields:
      exclude: [space_before_class, space_after_class]
      include: []           # if set: vary only these
      fixed: {imagecols: '2'}
    sampleContent:
      fields: {header: Unsere Leistungen}
      files: {assets: [EXT:sitepackage/Resources/Public/Docshots/team.jpg]}
      flexform: {}
    backendTabs: auto
    variants:
      default: {status: active, settings: {}, changedFields: []}
      imageorient-25:
        status: active
        settings: {imageorient: '25'}       # generated
        changedFields: [imageorient]        # generated
        title: Bild rechts im Text          # manual
        description: Der Text umfließt das Bild.
      my-combination:
        manual: true                        # own variant, kept as is
        settings: {imageorient: '26', frame_class: none}
        title: Links ohne Rahmen
```

Strategies:

| Strategy | Variants | Use |
|---|---|---|
| `none` | default only | plugins, elements without visual settings |
| `single` | default + each value of each field alone | documentation ("what does setting X do") |
| `pairwise` | every value pair of two fields at least once | regression screenshots |
| `full` | complete cartesian product (capped by `maxVariants`) | few fields only |

Vanished types/variants get `status: obsolete` (manual texts stay); `skip: true` excludes
a type or variant. YAML comments are not preserved – put notes into `notes:`.

## 2. `docshots:materialize`

```bash
vendor/bin/typo3 docshots:materialize --pid=42 --base-url=https://docshots.ddev.site \
    --create-backend-user --be-user=docshots --be-password="$DOCSHOTS_BE_PASSWORD"
```

* one page per type (`Docshots: <label>`, hidden in menus), one element per variant
* records are matched by `tx_docshots_key` (`textmedia__imageorient-25`) and only written when their
  content hash changed – repeated runs against a persistent instance are fast
* every FAL field the type shows (`type=file` or inline `sys_file_reference`) gets files: the
  `sampleContent.files` of the registry, otherwise a dummy – image fields (only image/media extensions
  allowed, or an image/crop configuration in `overrideChildTca`) get `docshot.svg`, other file fields
  `docshot.pdf`, each limited to what the field allows. Files are part of the content hash, so
  changed sample files are re-attached on the next run
* every text field the type shows gets lorem ipsum unless `sampleContent.fields`, a variant, `fields.fixed`
  or `defaults.excludeFields` sets it: `input` (title-like names such as header/title/name/author → short,
  others → a sentence, cut to `max`), `text` (rich text → HTML paragraphs, plain → two sentences),
  `email` → info@example.org, `link` → https://example.org. Skipped: read-only, numbers, dates, colors,
  code editors, numeric/date `eval` and `header_link`
* obsolete/skipped variants are hidden, not deleted; `--recreate` deletes and recreates,
  `--force` rewrites everything, `-t` limits to types
* `--create-backend-user` creates the runner's user (admin by default, `--no-backend-user-admin`),
  `--reset-password` updates its password

Lock file (`Build/Docshots/docshots.lock.json`):

```json
{
  "backend": {"loginUrl": "https://docshots.ddev.site/typo3/", "username": "docshots", "passwordEnv": "DOCSHOTS_BE_PASSWORD"},
  "types": {"textmedia": {"pageUid": 51, "pageUrl": "…/docshots-text-medien", "tabs": […]}},
  "elements": {
    "textmedia__imageorient-25": {
      "uid": 812, "frontendUrl": "…/docshots-text-medien#c812", "selector": "#c812",
      "backendUrl": "https://docshots.ddev.site/typo3/docshots/open?key=textmedia__imageorient-25"
    }
  }
}
```

**Backend URL:** edit-form URLs need a session-bound token. `/typo3/docshots/open?key=…` is a
public backend route that requires a logged-in user and redirects to the edit form
(which applies the normal permission checks). Disable it with `enableOpenRoute = 0`.

**Speed:** keep the docshot instance (DB + fileadmin) between runs, or snapshot the DB after
`materialize` and import it in CI / review environments.

## 3. `docshots:rst`

```bash
vendor/bin/typo3 docshots:rst --output=Documentation/ContentElements --text-language=de \
    --features=Build/Docshots/Features
```

One `<type>.rst` per content type plus `Index.rst` (toctree). Each page: description, a table of all
settings (tab, default, values, varied), and per variant a section with the settings, `..  docshot:`
blocks for [playwright-docshots](https://github.com/fucodo/fucodo-playwright-docshots) and the figures:

```rst
..  docshot: textmedia__imageorient-25.frontend
    @viewports:desktop @schemes:light
    Angenommen ich öffne das Inhaltselement "textmedia__imageorient-25" im Frontend
    Dann erstelle einen Screenshot

..  docshot: textmedia__imageorient-25.backend
    @viewports:desktop @schemes:light
    Angenommen ich öffne das Inhaltselement "textmedia__imageorient-25" im Backend
    Wenn ich auf den Tab "Medien" klicke
    Dann erstelle einen Screenshot "tab-1"

.. figure:: /Images/Screenshots/textmedia__imageorient-25.frontend/desktop-light-de.png
.. figure:: /Images/Screenshots/textmedia__imageorient-25.backend-tab-1/desktop-light-de.png
```

The blocks are RST comments, the documentation renderer ignores them. `--text-language` sets the
language of texts and steps (`de`, `en`), `--frontend-tags` / `--backend-tags` the runner tags
(viewport and scheme names from docshots.config.ts). The figure path comes from `imageTemplate`
(`{id}`, `{lang}`) and must match `output` of docshots.config.ts – `docshots:init` sets it.

`backendTabs: auto` shoots only the tab of the changed field (the default variant shows all tabs);
FlexForm sheets add a second tab click. `--features` writes the same scenarios as `.feature` files.
The RST files are always rewritten – texts belong in the registry. See `Documentation/Examples/`
(older format).

## 4. Runner: playwright-docshots + bridge

`Resources/Private/Playwright/typo3.steps.ts` is copied into the project by `docshots:init`. It adds

```gherkin
Angenommen ich öffne das Inhaltselement "<key>" im Backend|Frontend
Given I open the content element "<key>" in the backend|frontend
```

It reads the lock file (`DOCSHOTS_LOCK`), logs into the backend (`DOCSHOTS_BE_USER`,
`DOCSHOTS_BE_PASSWORD`, also from `.env`; the session is reused per worker), opens the edit form
top-level (no backend iframe) or the frontend page, and sets the element/form as active area.
Everything else uses the built-in sentences of the runner, so marks, arrows and masks work too:
`Dann markiere das Feld "Position und Ausrichtung" mit "1"` cropped to the form.

```bash
npx docshots lint
npx docshots test --grep textmedia__default    # one element
npx docshots update                            # only new/changed blocks
```

## Extending

* `ModifyVariantsEvent` (sync) – add, remove or change variants of a type
* `ModifySampleRecordEvent` (materialize) – change record fields / sample files per variant

## Tests

```bash
vendor/bin/phpunit Tests/Unit
```

Covers showitem parsing, displayCond, all strategies, registry merge/round trip and RST output.

## Known limits

* FlexForm TSconfig (`TCEFORM.tt_content.pi_flexform.…`) and multi-value fields (select multiple,
  bitmask checkboxes, relations) are not varied – use `manual: true` variants for those.
* `displayCond` with `REC`, `USER`, `VERSION` is treated as visible.
* Inside FlexForms nothing is filled automatically: no dummy files (`sampleContent.files` does not reach
  them either) and no lorem ipsum – set text values via `sampleContent.flexform`.
