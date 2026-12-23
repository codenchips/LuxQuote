# Permission System

Company App uses database-backed permission groups with a fixed application permission catalogue. The goal is to keep authorization checks stable in code while allowing admins to manage which groups receive each capability.

## Core Concepts

### Permissions

Permissions are fixed capability keys defined in `App\Enums\PermissionKey`.

Examples:

- `projects.view`
- `projects.update-lines`
- `pricing.view`
- `pricing.update`
- `validation.merge-lines`
- `output.produce-quote`
- `output.manage-document-packs`
- `output.produce-document-packs`
- `permissions.manage`

Do not create arbitrary permission keys from the UI. A permission is useful only when the codebase knows what behavior it controls.

### Groups

Groups are database records in `permission_groups`. A group is a bundle of permissions assigned to users through `users.permission_group_id`.

Default system groups are created by the permissions migration:

- `admin`
- `user`
- `sales`
- `technical`
- `manager`

Admins can create additional groups in the Filament Users area and choose from the fixed permission catalogue. Each group also has a default landing page selected from the existing pages, grouped to match the new sidebar sections: Dashboard, Projects, Salesforce, Visits, History, Specials, Products, Resources, Statistics, Users, Groups, or Teams. Existing and newly created groups default to Dashboard. After a normal login, the group setting controls the destination; an inaccessible selection safely falls back to Dashboard, while a valid intended URL from before login remains respected.

The sidebar has seven destinations for users with full access: **Dashboard**, **Projects**, **Salesforce** (Customers, Projects, Visits), **Catalogue** (Products, Specials), **Resources**, **Reporting** (Statistics, History), and **Administration** (Users, Permission Groups, Teams, Tools). Tools is available only to administrators. Section links open the first permitted sub-page; sections with no permitted pages are hidden. Desktop topbar links, mobile sub-navigation and hover/focus pop-out menus use the same permission-filtered page definitions. Hover menus also support touch click, Arrow Right to enter, Arrow Up/Down between links, and Escape to close and return focus. Existing page routes, server-side permission checks and saved landing-page values remain unchanged; permission keys remain distinct for each sub-page.

The Group create/edit form presents permissions once each under nine functional areas: Project, Users, Calendar, Pricing, Salesforce, Products, Resources, Validation, and Statistics. Project also contains revision, project/global history, output, and quote-approval capabilities; Users contains user, group, and team administration. One shared search field filters every area, and each area has its own Select all/Deselect all control. Group Details and Permissions are stacked as full-width panels so the permission labels have adequate room.

### Users

Users are assigned to one permission group on the User create/edit form. The Users table includes a searchable, multi-select Group filter using permission-group IDs, including custom groups; selected filters persist in the session. This uses the existing `users.view` access and does not grant group-management permissions. The legacy `users.role` column remains as a compatibility fallback, but day-to-day authorization should use permissions and groups.

`User::isAdministrator()` returns true when either:

- `users.role` is `admin`
- the assigned permission group slug is `admin`

`User::hasPermission()` returns true for admins before checking the assigned group. This gives Admin users access to protected capabilities. The optional `projects.create-non-salesforce` capability requires an explicit group assignment, including for Admin users.

### Protected Admin group

The system group whose immutable slug is `admin` is a protected authorization boundary:

- Admin-group members receive protected application permissions through the global authorization bypass, even if a permission pivot is unexpectedly missing. The optional `projects.create-non-salesforce` capability always checks the stored group assignment.
- The Admin group edit form protects its standard permission checkboxes as read-only. Saving restores protected assignments, and newly-created Permission records are assigned automatically. The exception is `projects.create-non-salesforce`, shown under Optional Admin permissions: it can be disabled and re-enabled, is not restored on save, and is excluded from the Admin authorization bypass.
- The rollout migration safely inserts any missing Admin permission links; it does not remove or rewrite existing permission assignments.
- Only an authenticated user who currently belongs to the `admin` group may assign another user to that group, remove a user from it, or delete an Admin-group user. Holding `users.*`, `permissions.manage`, or the legacy `role = admin` value is not sufficient.
- The final Admin-group member cannot be demoted or deleted, including by themselves, so the application cannot be left without an account capable of managing Admin membership.
- The User create/edit form hides the Admin option from non-Admin-group members and locks the Group field when they edit an existing Admin. Model observers repeat the same checks server-side so forged Livewire requests and direct model updates cannot bypass the UI.

## Filament UI

The left navigation groups permission-controlled features as follows:

- `Salesforce`
  - `Salesforce`: a single sidebar entry with Customers first, Projects second (`salesforce.view`), and Visits third (`calendar.view`) in the top-right subnavigation. Users with calendar-only access enter directly into Visits. Customers is a read-only searchable, sortable, paginated list of all readable Salesforce Accounts, including Consultants and Contractors, with Account IDs as record keys; names are display values and are never used to join records. Native Salesforce query cursors support lists beyond 2,000 rows, with batches cached for 60 seconds per authenticated connection and query. Projects retains the existing Opportunity table and URL. The global push switch is in the administrator-only Tools page, and the existing Salesforce group landing-page value opens Customers.
  - `Visits`: the Salesforce public calendar interface (`calendar.view`).
- `Admin`
  - `History`: the global activity log (`activity-log.view`). Its Action, searchable multi-select Who (user ID), searchable multi-select Reference (project ID), date range, and text search filters combine across the whole query before sorting and pagination. From/To dates display as DD/MM/YYYY and include the entire boundary dates. Either date can be omitted, and selections persist in the session. The existing activity-retention window still applies; these controls do not expose older or pruned records. Project-specific History keeps its existing project scope and controls.
  - `Specials`: special order code management (`specials.manage`).
  - `Products`: the product catalogue (`products.view`).
  - `Resources`: the private shared file library. Page access, uploads, display-name edits, and deletions use separate `resources.*` capabilities. Per-file permissions remain deliberately deferred; the Document Pack picker is separately governed by `output.manage-document-packs`.
  - `Statistics`: management usage, project, output, and commercial reporting (`statistics.view`). Monetary values additionally require `pricing.view`.
- `Users`
  - `Users`: create/edit users and assign them to a group.
  - `Groups`: create/edit permission groups and assign permissions.
  - `Teams`: create/edit teams and manage their membership (`teams.manage`).

Navigation placement does not grant access; each page and resource keeps its existing server-side permission guard.

History reference links open the project page only when the user has `projects.view` and the project is visible under the normal project scope; references for inaccessible or deleted projects remain plain text.

Refreshing a Salesforce-linked project's descriptive details is part of `projects.update-details`. Refresh first fetches a read-only preview of all available fields populated by the original import, including unchanged values, showing current and Salesforce values with individual and bulk selection. Applying saves only selected preview values, rejects expired or stale selections, and preserves every unselected field. Preview tokens are bound to the requesting user and project. Cover fields additionally require both `pricing.view` and `cover.update`, and approved revisions remain locked. The action is available only inside the Project Details form for a linked project, repeats the permission check server-side, and is read-only toward Salesforce. Salesforce Amount is offered as Value only with both `pricing.view` and `pricing.update`; selecting it replaces the local Value, while deselecting it preserves the local Value. No refresh writes are pushed to Salesforce.

Project ownership reassignment is controlled by record ownership rather than a group permission. Only the user currently stored as the LuxQuote project's creator can see and submit the **Reassign** action. The transaction repeats that ownership check immediately before changing `projects.user_id` and the displayed creator email. Selecting a new LuxQuote owner does not read from or write to Salesforce, and administrators cannot bypass the current-owner rule.

The Projects table bulk actions require `projects.update-details` and use the normal project visibility scope. Archive follows the existing archive capability. Bulk owner changes repeat the current-owner check for every selected project and update the creator email; a denied record rolls back the entire selection. Status and visibility changes reject archived projects and approved revisions. Status choices exclude approval and quotation states, which are controlled by their respective workflows; Design Complete additionally requires `projects.mark-design-complete`. Team visibility can only be assigned to a team the acting user belongs to. These checks are repeated server-side.


The `Permissions` resource still exists, but it is hidden from the left navigation with:

```php
protected static bool $shouldRegisterNavigation = false;
```

The permissions catalogue remains directly accessible to authorized users if linked manually, and tests can still render it. It is read-only by design.

The **History** page is controlled by `activity-log.view`. History is retained for the configured number of months (three by default); there is no separate archive page or archive permission.

The **Statistics** page is controlled independently by `statistics.view`, which defaults to Admin and Manager. This grants access to operational counts, charts, and project/output reporting, but does not grant commercial visibility. Net values, gross values, Cover percentages, and value-by-owner figures are included only when the same user also has `pricing.view`; both the service payload and Blade output omit those values otherwise. Statistics remains available as a group landing page only when `statistics.view` is granted.

## Authorization Flow

`projects.update-creator-email` and `projects.update-date` independently allow editing Created By (email) and Date on local and Salesforce projects. Both default to Admin only and appear under Project permissions. They require the existing project-details access and respect approved-revision/editing locks. Server-side form normalization preserves stored values without the corresponding permission; new projects use the signed-in user email and today’s date. Editing Created By email changes that display field only; `projects.user_id` and ownership reassignment rules remain unchanged.

New projects default to Salesforce mode for every group. The `projects.create-non-salesforce` permission controls visibility of the Salesforce Project switch and the ability to create a local project, in addition to `projects.create`. It defaults to Admin only. Creation enforces this permission server-side and requires a Salesforce project selection in Salesforce mode. Copy project also requires this permission because copies are local projects. Existing projects retain their type, and existing project visibility and editing permissions remain in effect.

All permission gates are registered in `App\Providers\AppServiceProvider`.

Each `PermissionKey` case is registered as a Laravel Gate:

```php
$user->can('pricing.view')
$user->can('projects.update-lines')
$user->can('revisions.approve')
```

Legacy gate aliases also exist for older code paths, for example:

- `view-products` maps to `products.view`
- `import-products` maps to `products.import`
- `view-users` maps to `users.view`

New code should use the dotted permission keys from `PermissionKey`.

## Current Default Matrix

| Capability | Admin | User | Sales | Technical | Manager |
|---|---:|---:|---:|---:|---:|
| View projects | x | x | x | x | x |
| Create projects | x | x |  |  | x |
| Create non-Salesforce projects | x |  |  |  |  |
| Edit project details | x | x |  |  | x |
| Edit project creator email | x |  |  |  |  |
| Edit project date | x |  |  |  |  |
| Edit project areas / line items | x | x |  | x | x |
| Manage project tenders | x | x |  | x | x |
| Mark design complete | x | x |  | x | x |
| Delete projects permanently | x |  |  |  |  |
| Delete archived projects permanently | x |  |  |  | x |
| Create project revisions | x | x |  |  | x |
| View project history | x | x | x | x | x |
| View global history | x |  |  |  | x |
| View management statistics | x |  |  |  | x |
| View validation page | x |  | x | x | x |
| Run validation | x |  |  | x | x |
| Edit validation line items | x |  |  | x | x |
| Flag validation line items | x |  |  | x | x |
| Merge validation line items | x |  |  | x | x |
| Approve validation line items | x |  |  |  | x |
| Approve and lock project revision | x |  |  |  | x |
| View output page | x | x | x | x | x |
| Produce unpriced schedule | x | x | x | x | x |
| View prices | x |  | x |  | x |
| Edit prices | x |  | x |  | x |
| Edit cover percentages | x |  | x |  | x |
| Produce priced schedule | x |  | x |  | x |
| Produce quote | x |  | x |  | x |
| Manage document packs | x | x | x | x | x |
| Produce document packs | x | x | x | x | x |
| View output history | x | x | x | x | x |
| Request quote approval | x |  | x |  | x |
| View products list page | x |  |  |  | x |
| Import / fetch products | x |  |  |  |  |
| Manage special order codes | x |  |  |  |  |
| View resources page | x |  |  |  |  |
| Add resources | x |  |  |  |  |
| Edit resources | x |  |  |  |  |
| Delete resources | x |  |  |  |  |
| View company calendar | x | x | x | x | x |
| Create company calendar events | x | x | x | x | x |
| Update company calendar events | x | x | x | x | x |
| Delete company calendar events | x | x | x | x | x |
| View Salesforce customers and projects | x |  |  |  | x |
| Edit Salesforce customer defaults | x |  |  |  | x |
| Manage Salesforce push switch | x |  |  |  |  |
| View users list page | x |  |  |  |  |
| Create users | x |  |  |  |  |
| Edit users | x |  |  |  |  |
| Delete users | x |  |  |  |  |
| Manage teams | x |  |  |  |  |
| Manage groups / permissions | x |  |  |  |  |

## Document Pack Permissions

Document packs deliberately separate editing from output:

- `output.manage-document-packs` allows a user to create, rename, reorder, update, and delete packs, uploaded Custom PDFs, and template/generated pack entries.
- `output.produce-document-packs` allows a user to request the merged PDF download.
- `output.history.view` allows a user to see the Output page History tab and regenerate previously generated Quote, Schedule, and Document Pack PDFs from the logged output options.

These permissions do not bypass the permissions of generated contents:

- A Quote role also requires `pricing.view` and `output.produce-quote`.
- A Schedule role also requires `output.produce-unpriced-schedule`.
- A pack containing a Quote cannot be generated until the selected revision is validated and approved.

The builder offers **Select Resource**, **Custom PDF**, **Standard Legal Page**, **Quote**, and **Schedule** for new items. Select Resource opens a PDF-only picker with Preview and Add actions. Access follows `output.manage-document-packs` and does not require or grant `resources.view`, so users can use library PDFs in packs without access to the standalone Resources page. The selected PDF is copied into managed document-pack storage when the pack is saved, so later renaming or deleting the library Resource does not break the saved pack. Legacy saved **Cover** and uploaded **Legal** items remain supported, but they are not offered in the new-document dropdown.

Users with `output.manage-document-packs` can also save the current ordered builder contents as a reusable template and apply any template visible to them. Template visibility follows the Project rules: Open templates are available to all authenticated Document Pack users; Private templates are limited to their owner and admins; Team templates are available to their owner, admins, and members of the selected team. Template selection and template-item preview routes repeat both the capability and record-visibility checks server-side.

Quote and Schedule entries are stored in a template as dynamic placeholders and generate from the destination project/revision. When a user without quote-production permission applies a template, its Quote placeholder is omitted with a warning; other entries retain their relative order. Static Resource or uploaded PDFs are copied into template-owned storage when the template is saved, then copied again into project-pack storage when the resulting pack is saved. Consequently, deleting a source Resource cannot break a template, and later template changes or deletion cannot alter an already-saved project pack.

Each generated Quote or Schedule item can store its own area scope and Include datasheets choice. These options use the existing `output.manage-document-packs` capability; they do not introduce a broader output permission. Selected areas are saved by name so a template can resolve them against the destination revision. Missing or renamed areas require the user to refresh the item before generation, and the queue/controller repeat that validation server-side.

When a saved pack contains a Quote and the project has Tenders, generation uses the same Tender selection pattern as Quick Output. Every selected Tender produces a separate complete pack with its own Quote cover sheet; clearing all selections produces one pack without a cover sheet. Tender IDs must belong to the current project and are checked at queue submission and again by the PDF service. Quote, pricing, approval, and document-pack generation permissions remain mandatory.

Successful Document Pack generations appear alongside Quotes and Schedules in Output History. New records snapshot the pack name, revision, Tender/cover choice, and whether any generated pack item included datasheets. Older retained pack logs remain visible, with details that were not historically recorded shown as unavailable. Regeneration is offered only while the referenced pack still exists and the user retains the pack plus contained-output permissions.

The UI hides unavailable roles and disables blocked generation, while Livewire methods, the download controller, and the merge service enforce the same rules server-side. Pack and revision IDs must belong to the current project; non-admin users remain limited to Open projects or projects they own.

User-triggered Quote, Schedule, shared-datasheet, and Document Pack PDF generation runs through the durable PDF queue. Queue submission, status polling, and manual retry routes repeat the relevant output capability and project-visibility checks server-side. Generation status and prepared download details are private to the user who requested them; even an administrator cannot inspect another user's queued download through these routes. A queued Document Pack is checked for Quote and Schedule sub-permissions before it is accepted and again when the worker generates it.

## Global Pricing Rule

`pricing.view` is the global switch for price visibility.

The project page's Pricing mode requires `pricing.view`. It groups the viewed revision's lines by SKU and Ref without changing areas or quantities; blank codes stay separate. The read-only RRP column shows the current catalogue price for the SKU, or a dash when none exists, under the same `pricing.view` permission. Ref editing requires `projects.update-lines`, and nonblank Refs cannot be assigned to different SKUs in the viewed revision. Matching SKU and Ref groups merge visually after a Ref change; blank Refs are allowed. Price edits affect every line with the same SKU, including other Ref groups, and require both `pricing.update` and `projects.update-lines`. Both edits follow the project edit lock and approved-revision restrictions. The server checks permissions and scopes every affected line to the current project and viewed revision. Different existing prices are shown as Mixed until the user enters a replacement.

If a user does not have `pricing.view`:

- Hide price columns and project totals.
- Hide priced outputs such as quote PDF and priced CSV.
- Hide pricing-related project detail fields such as cover and value.
- Avoid showing price mismatch controls on validation screens.

If a user has `pricing.view` but not `pricing.update`:

- Price values may be visible.
- Price fields must be read-only.
- Server-side mutation methods must reject price updates.

Any code that allows `pricing.update` should assume `pricing.view` is also required.

Cover percentages and calculated net prices are price-related. Users need `pricing.view` to see Has Cover, Cover Direction, Cover values, Net Price, and Net Project Total. They also need `cover.update` to change the project Cover configuration, project line Cover overrides, or unresolved validation issue values. Validated/approved rows show Cover values as read-only text.

For Cover-enabled projects, Pricing mode displays Cover 1–3 in separate columns before the price columns. A whole-number edit applies to the displayed SKU and Ref group, using `pricing.view` and `cover.update` and the existing project and revision locks. Blank values continue to inherit the project defaults; mixed values are indicated without changing them. Existing fractional values are preserved until edited.

Cover controls and calculations are active only when `projects.has_cover` is true. Enabling Cover on a project defaults Cover 1, Cover 2, and Cover 3 to `5.00`, `5.00`, and `0.00`. Blank line-level Cover values inherit the project Cover defaults. Validation should only flag Cover when the effective line values differ from the project defaults, and it must not emit Cover issues for projects without Cover enabled.

When Project Details changes Cover and the active revision has lines, users must confirm before saving and can choose to keep or overwrite line Cover overrides. A nonblank line value that differs from the previous project value is treated as an override; values equal to the previous default cannot be identified as manually entered. Keeping overrides preserves those individual values while updating the other Cover fields. With Cover turned off, retained overrides remain stored but do not affect prices; other line Cover values are cleared. Cancelling leaves the project and lines unchanged. The change invalidates revision validation and keeps approved revisions locked. The Salesforce details refresh separately asks whether to refresh Cover: No preserves it while applying the other selected fields, and Yes applies Salesforce Cover to the active revision's lines, including overrides. These operations retain the existing `projects.update-details`, `pricing.view`, and `cover.update` checks.

For Cover-enabled projects, Net is always the lower amount and Total is always the higher amount, regardless of Cover Direction. With deducted Cover, the stored `project_lines.unit_price` is Total; with added Cover, it is Net. All price-visible schedule, validation, PDF, CSV, and project-total displays must derive their labelled Net/Total values through the `ProjectLine` Cover calculation methods.

Project currency is display-only. The `projects.currency` value changes whether price-visible screens and PDFs display `£` or `€`; it does not convert stored numeric prices, run exchange-rate maths, or change Salesforce Amount payload values. Currency controls are still price-related UI, so they follow `pricing.view` visibility and project-detail edit guards rather than having a separate permission.

Validation flagging is controlled by `validation.flag-lines`. Flagging an issue or validated line must collect a short note, store it against the affected line(s), and keep the same server-side editable-revision guard as other validation mutations.

Revision comparison is read-only and follows `validation.view`; it does not introduce a separate capability. The Compare action is available only when the current project has at least two revisions, and the server verifies that both selected revision IDs belong to that project. Commercial fields remain independently protected: users without `pricing.view` do not receive or render Unit Price or effective Cover differences.

## Salesforce Push Control

The administrator-only Tools page contains the global persistent Salesforce push switch.

Linked projects show a locally cached Salesforce won indicator to users who can view the project; the Salesforce stage in its tooltip additionally requires `salesforce.view`. An hourly background job reads Opportunities in batches, keeps separate live and sandbox status snapshots, and does not overwrite project details or alter last-edited metadata. Failed or missing Salesforce records retain the last known status; an unverified status remains unknown.

The Tools page also allows administrators to switch the global Salesforce environment between Live and Sandbox. The default is Live. Both the page and the switch enforce administrator access server-side; Sandbox must be configured separately, and the selection applies to all users and background jobs.

Tools also allows administrators to schedule or cancel a future maintenance notice, download a MySQL database dump, and import a trusted complete SQL dump. The page, state-changing methods, and both database routes enforce the administrator check. Import requires the exact database name to be typed, blocks while requests, jobs or scheduled tasks are running, and takes a private pre-import backup before executing SQL. It supports only dumps containing the current set of tables and rejects dumps with pending migrations after restore. A failure after SQL starts leaves maintenance mode enabled for operator recovery. Database dumps include sensitive records but do not contain uploaded files. SQL can execute database commands, so administrators must import only trusted files. The scheduled end time is an estimate: access is restored only after the deployment completes successfully. Once the start time arrives, authenticated sessions are invalidated on their next request, including sessions that return after the deployment.

Users with `salesforce.view` can still search and import Salesforce projects. Only administrators can pause or resume outbound Salesforce writes in Tools; assigning `salesforce.manage-push` to a non-administrator does not grant access to Tools. The switch stores its global state in `app_settings` and must stay where it was set across logout/login and page refreshes. When pushes are paused, the app must not upload quote/schedule PDFs or update Opportunity Amount values, but read-only Salesforce pulls remain available.

Salesforce Customers and Salesforce Projects rows open a details dialog, fetching fresh Account or Opportunity data by Salesforce ID. Both tables use unstriped rows and the Projects-style filter popover with active filter indicators. Customers show Owner names by default and can filter by Customer Name, Customer Type and Owner (using Salesforce Owner IDs, with searchable name labels); phone/address filters are not offered; Salesforce Projects can filter by open Opportunity Stage. Filters are applied in Salesforce before pagination, retain the existing `salesforce.view` guard, and persist in the session. Both tables use Salesforce IDs as row keys, and details requests repeat the `salesforce.view` guard. Salesforce-sourced fields remain disabled and are never written back. Salesforce IDs remain internal and are not offered as visible fields or columns. Customer Billing and Shipping addresses come from Salesforce and are collapsed by default. Account Type uses the Salesforce picklist when metadata is available. Project dialogs remain read-only; forced submissions are rejected. Project Amount is queried and included in dialog state only with `pricing.view`; customer details expose only the displayed contact and address fields. Missing optional Salesforce fields fall back to the fields already used by the corresponding table. No Account or Opportunity changes are written by these dialogs.

Customer **Default cover** uses the `salesforce.customers.update` permission, initially assigned to Admin and Manager. Viewing defaults also requires `salesforce.view` and `pricing.view`; editing requires all three capabilities, independently of project `cover.update`. The server checks these permissions again on save and verifies the Account by ID. The three local percentages accept whole numbers from 0 to 999, with an Added/Deducted direction. Defaults are stored against the unique, case-sensitive Salesforce Account ID, initially 5% / 5% / 0% with Added direction. For new Salesforce projects with a linked customer, the verified customer's values and direction populate the form as suggestions. Users with `pricing.view` and `cover.update` can override them or turn cover off for that project; creating a project never changes the customer defaults. Users without those permissions receive the verified customer defaults and cannot override them. Existing projects and selective refresh behavior remain unchanged. Editing customer defaults never reprices existing projects.

## Calendar

The **Salesforce → Visits** page is controlled by `calendar.view`. Every default permission group receives this capability, while custom groups can omit it. It reads room bookings from the configured Salesforce Visits public calendar and displays them in month, week, and day views.

Creating an event requires `calendar.create`. Clicking or dragging across empty calendar slots opens a create modal pre-filled with the selected date and time; a single timed-slot click defaults to a one-hour event. Salesforce field createability is checked where metadata is available, and the server always assigns the event to the configured Visits public calendar.

Updating an existing event requires `calendar.update`. The modal keeps Salesforce Owner and Created By read-only, validates that the event still belongs to the configured Visits calendar, and allows changes to Subject, Location, Type, dates, times, and all-day status.

Deleting an event requires the separate `calendar.delete` permission. The event modal shows a red Remove event action only to permitted users and requires a second explicit confirmation. Immediately before deleting, the server verifies that the event still belongs to the configured Visits public calendar. Missing Salesforce delete rights, stale or inaccessible records, paused Salesforce pushes, and transport failures leave the event intact and return a user-friendly error.

Salesforce field permissions and transport failures are treated defensively. Calendar reads retry without optional Owner/Created By relationships, Type, or Location when those fields are unavailable, while malformed individual records are skipped without losing valid events. Event describe metadata makes non-updateable fields read-only in the modal. If metadata or Salesforce connectivity is unavailable, Type changes are disabled, lists fall back to an empty state with one notification, and other edits use Salesforce as the final authorization check. Failed create/update/delete requests keep the action open, return a user-friendly message, and do not record completed activity.

Successful calendar creates, updates, and deletions are appended to the global activity history as `calendar.created`, `calendar.updated`, and `calendar.deleted`. Each entry snapshots the acting user, calendar name and ID, Salesforce event ID, subject, dates, and times. History rows use `Calendar` as their Reference and display `Action - Subject - Dates / Times`, with Created in green, Updated in blue, and Deleted in red. Failed Salesforce actions are not recorded as completed calendar activity.

## Special Order Codes

The **Specials** page is controlled by `specials.manage`. Special order codes are local rules used when users type or paste a code that needs special quote/schedule handling rather than a product catalogue match.

Each special order code defines the canonical code and description to use on project lines, whether the line requires validation approval, whether it appears on Schedule PDFs, and whether it appears on Quote PDFs.

The initial special is `NO OFFER`, which is matched case-insensitively with or without spaces. It uses the description "No equivalent Tamlite offering available.", does not require approval, and appears on schedules and quotes by default.

## Resources

The standalone **Admin → Resources** page uses four separate capabilities:

- `resources.view` controls navigation, page access, lightbox previews, downloads, and whether Resources may be used as the group's landing page.
- `resources.create` controls the Add Resource page and file upload.
- `resources.update` controls the display-name edit modal. It does not allow replacing file contents or changing the stored filename.
- `resources.delete` controls permanent deletion of the resource metadata and its managed private file.

All four capabilities default to Admin only. User, Sales, Technical, Manager, and custom groups receive no standalone Resources access until an administrator selects the required capabilities in the Groups form. Document Pack users do not need `resources.view`: `output.manage-document-packs` grants access only to the PDF picker and its project-scoped previews. Per-file access rules are not part of this first permission layer.

## Teams

Teams are independent of permission groups. A user may belong to many teams, and a team may contain many users. Team membership controls visibility for projects marked as team-scoped; it does not grant or remove application capabilities.

The Teams resource is controlled by `teams.manage`. Users with that permission can create, edit, and delete teams and manage team membership. Users can see their own team memberships on the profile page.

The profile page includes a user-owned **Project list view** preference. The default is **All available projects**, which uses the normal project access query. A user may instead choose one team they belong to, which applies that Team filter by default when they open the Projects table. This is a display preference only; it does not grant access to projects outside the normal Open, Private, and Team visibility rules.

Project visibility supports:

- `Open` — all logged-in users who can view projects may see it.
- `Private` — only the project owner and admins may see it.
- `Team` — the project owner, admins, and members of the selected team may see it.

The project page **Design Complete** status toggle is controlled by `projects.mark-design-complete`. It changes only the visible project status and does not unlock approved revisions, change line validation, grant pricing access, or change output permissions.

The project-list **Delete permanently** submenu action is controlled independently by `projects.delete-permanently`. It defaults to Admin only, may be granted to any group, and remains limited to active projects.

Archived project rows replace the Details pencil with a bin action controlled by `projects.delete-archived`, initially assigned only to Admin and Manager. This permission is independent of active-project deletion and project editing. Confirmation is required. The deletion service repeats permission, project visibility and archived-status checks against the locked database record, so restoring a project while its confirmation is open prevents deletion. Deletion removes all revisions, areas, lines, tenders, locks, presences, document packs and their uploaded files, PDF generation records and their prepared downloads, and the project's activity/reporting history. A single global deletion audit entry is retained. Shared catalogue products, users and resource-library originals are unaffected. Restore remains controlled by `projects.update-details`.

## Project Tenders

Project Tenders are local links between a Project and Salesforce contractor Accounts that may tender for the project. The project page **Tenders** modal is visible from the project page, while adding, removing, and choosing a primary tender Account uses `projects.manage-tenders` and repeats that guard server-side.

The first implementation stores Salesforce Account ID and Account name locally in `project_tenders`. It only reads Salesforce `Account` records; it does not create, update, or delete Salesforce `Tender__c` records yet.

## Adding New Functionality

When adding any new user-facing page, action, export, mutation, button, table column, form field, or route, review permissions as part of the feature work.

Use this checklist:

1. Decide whether an existing permission controls the behavior.
2. If no existing permission fits, add a new case to `App\Enums\PermissionKey`.
3. Add the permission label, category, description if needed, and default group assignments in `PermissionKey::defaultGroups()`.
4. Add or update UI visibility checks using `$user->can('permission.key')`.
5. Add or update server-side guards with `abort_unless()`, resource authorization, or action visibility as appropriate.
6. If the feature exposes prices, apply the global `pricing.view` and `pricing.update` rules.
7. Update tests to cover at least one allowed group and one denied group for meaningful behavior.
8. Update this document when the permission matrix or behavior changes.

## Testing

Focused permission tests live in:

- `tests/Feature/AdminPermissionGateTest.php`
- `tests/Feature/AdminPermissionResourceTest.php`
- `tests/Feature/AdminDocumentPackTest.php`

Related feature tests should be updated when permission behavior changes, especially:

- `tests/Feature/AdminUserResourceTest.php`
- `tests/Feature/AdminProjectResourceTest.php`
- `tests/Feature/AdminProjectValidationTest.php`
- `tests/Feature/AdminProductResourceTest.php`

Run focused tests with:

```bash
vendor/bin/sail artisan test --compact tests/Feature/AdminPermissionGateTest.php tests/Feature/AdminPermissionResourceTest.php
```

Run related coverage with:

```bash
vendor/bin/sail artisan test --compact tests/Feature/AdminUserResourceTest.php tests/Feature/AdminProjectResourceTest.php tests/Feature/AdminProjectValidationTest.php tests/Feature/AdminProductResourceTest.php
```

After PHP changes, run:

```bash
vendor/bin/sail bin pint --dirty --format agent
```

## Troubleshooting

If the User edit form or Groups page reports a missing `permission_groups` or `permissions` table, run:

```bash
vendor/bin/sail artisan migrate --no-interaction
```

If an Admin user is unexpectedly denied access, check both:

- `users.role`
- assigned `permissionGroup.slug`

Admin access to protected capabilities is granted through `Gate::before()` and `User::isAdministrator()`. The optional `projects.create-non-salesforce` permission instead uses the stored group assignment and can be disabled for Admin.

Schedule output includes an optional **Cover Page** switch, off by default. It adds two dynamic introductory pages under the existing `output.produce-unpriced-schedule` gate. Quotes do not use this option. The same two-page cover is available as a template item in document packs; its preview requires project access and `output.manage-document-packs`, and pack generation retains `output.produce-document-packs` authorization. It displays project identity, the schedule's Prepared by name, and the current date, without pricing.

The Customers table has a **Past projects** icon-and-count button column (counts include all linked Salesforce projects and are fetched in one cached aggregate query for each visible page) under `salesforce.view`, replacing its phone and address columns. It opens a separate **Past Projects** dialog; the customer details dialog retains its contact and address fields and has no project-history accordion. Projects are fetched after the history dialog opens from Salesforce Opportunities linked by `AccountId`, including closed and won projects, newest first and five per page. Dates and statuses come from Salesforce; no pricing fields are queried. Pagination reuses Salesforce query cursors and connection-scoped short-lived caching. LuxQuote matches use Opportunity IDs, never names or references. Links require `projects.view` and the existing open/private/team project visibility scope; inaccessible local projects are not disclosed. Public loading methods recheck Salesforce access and require the currently mounted Past Projects dialog. Loading errors offer Retry and no Salesforce writes occur.

Salesforce Projects shows Customer Name by default, using the imported miscellaneous customer display name when available and otherwise `Account.Name`. In the project details dialog the name is a read-only link to the Customers page's existing `viewRecord` modal, keyed by Salesforce Account ID. Customers can resolve such links outside the current table page or saved filters by fetching the Account directly; both record resolution and dialog mounting retain `salesforce.view` authorization. Missing Account IDs show plain text, not a guessed name-based link, and invalid IDs are rejected before lookup.

Business units further restrict project visibility for every user, including administrators: a project must match one of the user’s assigned units as well as the normal project visibility rules. User business units are maintained through the Users create and edit permissions and displayed read-only on the user profile. Existing users and projects are assigned Lighting by the forward migration. New projects require an assigned unit; Salesforce refresh can supply a recognised business unit when available.
