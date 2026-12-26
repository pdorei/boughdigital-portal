# Interface conventions

The portal has one set of shared components and one stylesheet, `resources/css/app.css`. Use them before writing page-specific markup or CSS.

## Page structure

- `PageHeader` holds the title and takes `count` (list total), `status` (a badge) and `action` (the primary button). The top bar shows only the breadcrumb.
- List page order: header, filters, table, pagination. Use `EmptyState`, `ErrorState` and `LoadingState` for the other states.
- `grid-two` puts main content beside a narrower column. A single child takes the full width.
- Do not put a framed card inside a card. Use `<Card flat>`, or `form-section` in forms.
- `CollapsibleCard` is a full-width card that opens and closes below its header (see Admin → Connections). The parent holds `open`, so it can open the card to show an error. Stack several in `collapsible-list`. The content stays mounted, so unsaved values are kept.

## Showing data

- `DetailList` shows label and value pairs in columns. Use `single` for one column and `block: true` for long text. Falsy items are skipped, so permission checks can be written inline.
- `StatsGrid` shows statistics. `featured` lays them out in one, two or four columns; `icon` and `variant` give a tile its colour. When the colour has a meaning, also set `state` to say it in words.
- `DisplayField` is one label and value row. `multiline` puts the text below its label.

## Forms

- `form-row` is two columns and `form-row form-row-3` is three. Both collapse on small screens.
- Long fields (titles, URLs, descriptions) take the full width.

## Tables

- `Table` turns each row into a labelled card when its container is narrower than 620px, or 800px with `wide`. `wide` is the default above six columns. This follows the container and not the screen.
- Column labels must be plain strings, because the card view reuses them.
- Set `cellClassName` to `cell-nowrap` for dates and short codes, or `cell-break` for emails and URLs.
- Put secondary text under the main value with `cell-sub`.
- Record actions go in `RowActions`.

`usePaginatedList` keeps the current rows while the next page or filter loads. Use `keepRows: false` when old rows must not stay visible.

## Overlays and messages

- `Modal`, `Drawer` and the mobile navigation share `useOverlay`: focus trap, Escape, scroll lock and focus return. Use it for any new overlay.
- `<Toast stamp={feedback}>` floats over the page. It closes after 6 seconds, except for errors. Without `stamp` it stays in place.

## Scrolling

The page must never scroll sideways. Only these may scroll inside the page: sidebar navigation, tab rows, modals, drawers, dropdowns, text areas and console output. Fix the element that is too wide instead of adding `overflow-hidden` to a parent.

## Motion

Motion is CSS only; there is no animation library. The tokens are in `:root` in `app.css` and are mirrored in `resources/js/utils/motion.js`. Change both together.

| Token | Time | Used for |
| --- | --- | --- |
| `--motion-fast` | 120ms | Hover, press, menu exit |
| `--motion-base` | 180ms | Dropdowns, fades |
| `--motion-dialog` | 220ms | Modal entrance, collapsible card |
| `--motion-slow` | 260ms | Drawer and mobile navigation |

- Animate `transform` and `opacity` only. `CollapsibleCard` is the one exception: it animates its grid row to push the content below.
- `useMountTransition` keeps an element mounted while it leaves. `useExitGhost` does this for overlays that the parent unmounts.
- Do not replay entrance motion when a list is searched, filtered or refreshed.
- Reduced motion is handled centrally at the end of `app.css`. New movement needs an entry there.
