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
- `StatsGrid` shows statistics, with the same coloured tiles on every page. Give each tile an `icon`, and a `variant` for its colour; the columns follow the number of tiles and the space there is. Red means that somebody has to act: use `NEEDS_ATTENTION`, which also says it in words.
- `ColumnChart` and `BarList` are the only charts. Every value is also in a table under the chart. Colours come from `--chart-1` and `--chart-2`.
- `DisplayField` is one label and value row. `multiline` puts the text below its label.

## Loading and changing data

- `useResource` loads one record or an unpaginated list. Wrap it in `Resource` for the loading and error states.
- `useAction` runs one change at a time and gives the message for `Toast`.
- `useUrlTab` keeps the selected tab in the address.
- `useDraft` autosaves the editor and stops when someone else saved first.

## Client portal

`PortalLayout` is the layout for clients. Do not reuse staff components that load staff APIs there.

## Forms

- `FormModal` builds a dialog form from a list of fields and shows Laravel’s validation errors.

- `form-row` is two columns and `form-row form-row-3` is three. Both collapse on small screens.
- Long fields (titles, URLs, descriptions) take the full width.

## Tables

- The workspace menu is made in `constants/routes.js`: every page has one `home` section, and the menu follows the order of `PAGES`. `ROLE_SECTIONS` holds the few pages a role finds in another place (Writer and VA). A page a role can open is always listed, in its section. The sidebar hides pages the user cannot open and sections without a page. The client portal has its own list, `PORTAL_NAV_ITEMS`. Counts come from `/{workspace}/api/nav-badges`. The platform menu is `ADMIN_NAV_ITEMS`. To open a workspace page there, wrap it with `inChosenWorkspace` in the router: the page takes `base` and `action` (the workspace picker) and starts afresh when the workspace changes.
- `Tabs` wrap onto more lines on a narrow screen. They never scroll sideways.
- `Table` turns each row into a labelled card when its container is narrower than 620px, or 940px with `wide` (a screen of about 1,240px). `wide` is the default above six columns. This follows the container and not the screen.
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
