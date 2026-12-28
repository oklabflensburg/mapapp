# Observation Relations (one observation = one node relation)

**Status:** Implemented (2026-11-25). Design agreed with the product owner the same day; see "Verification (2026-11-25)" below for evidence and limitations.
**Confirmed decisions:** every observation — also point and whole-way observations — becomes its own node relation; the cross-section key grammar drops the index segment (the kept-index alternative is recorded as an open question); existing observation content was deleted wholesale (content reset, as in [osm-aspect-naming](../osm-aspect-naming/spec.md)) instead of migrated.
**Code:** backend `NodeGroupManager` (single-tag contract, per-range echo, delete), `NodeGroupController` (DELETE endpoint), `StreetPartAspects` (grammar `<type>.<side>.<aspect>`), `WayObservationVocabulary::validateRelation` (whole-way vocabulary), `ObservationTranslations::saveGroup` (relation translation proposals), `Doctrine/TagApprovalListener` (range-scoped supersession), `PendingRelationObservationCrudController` (one row per pending observation); retired `AspectObservationApproval` and `NodeRelationMerge` with their tests. Frontend `CrossSectionComposer.vue` (element rows), `NodeTagPanel.vue` (observation-centric save), `OsmMap.vue` (one relation per observation on batch save), `crossSection.ts`, `tagDrafts.ts`, `stores/nodeGroups.ts` (translation proposals, remove), `map/nodeGroupLayer.ts` (point-observation markers). Reset migration `backend/migrations/Version20261125120000.php`.
**Related:** builds on the flows of [editor-observations](../editor-observations/spec.md), [way-observations](../way-observations/spec.md) and [street-part-aspects](../street-part-aspects/spec.md); the per-relation direction rule of [relation-parent-direction](../relation-parent-direction/spec.md) applies unchanged to every observation relation; routing consumption follows [aspect-route-preferences](../../routing/aspect-route-preferences/spec.md).

## Problem / intent

Today a node relation (`NodeGroup`) is one marked range of a way carrying arbitrarily many tags: a composed cross-section of aspect tags (`<type>.<side>.<index>.<aspect>`) plus free-form custom observation tags, all sharing the same member range and moderation state on that relation.

A user who observes that a street's surface is asphalt from way node A to B, but its width is only 2 m between B and C, cannot express this: both observations have to live on the one relation covering one range. The range belongs to the relation, not to the observation — but in reality every observed aspect has its own extent along the street.

The change: **one observation = one node relation.** Each observation — a street-part aspect, a custom tag on a range, a whole-way observation, a point observation — is persisted as its own relation that carries exactly one tag and its own member range. Relations stop being cross-section composites and become the atomic unit of observation, range and moderation.

## Definitions

- **Observation** — one key/value pair proposed by an editor, pending moderation. Under this spec an observation is *identical* to its relation: creating, editing and approving an observation always means creating, editing and approving its relation.
- **Single-tag relation** — a node relation carrying exactly one observation tag. Any relation written through the observation flows is single-tag; relations with a tag count other than one are rejected by the observation API.
- **Range** — the ordered member nodes of an observation relation: the stretch of the parent way the observation describes.
- **Element (derived)** — a physical cross-section element such as "the sidewalk on the left". No longer stored as an index inside a key; derived from observations sharing parent way, type, side and overlapping ranges. Routing and moderation never need the derivation; only display grouping might (open question).
- **Anchor node** — the single member of a point observation relation: the OSM node (or feature identity) the observation is about.

## Requirements

### R1 — Every observation is its own relation
- At most one tag per relation save: two or more tags are a validation error (HTTP 422). A naming-only relation (metadata, no observation — a named street part without observations) may save without a tag; relation names live in the `NodeGroup.name` column.
- Creating an observation always creates a new relation. Editing an observation's value edits its relation's one tag. Deleting an observation deletes its relation (`DELETE /api/node-groups/{id}`, creator or admin, only while unapproved).
- The relation **name stays metadata**, not an observation, and is never stored as a relation tag. Node names remain node metadata (name tags).
- The approved-echo rule carries over: saving a key/value identical to already approved content on the same range creates no new pending observation.

### R2 — Each observation has its own range
- **Street-part observation:** members are the marked consecutive way nodes of the parent way (minimum two, as today an area needs at least two points).
- **Whole-way observation:** a single member — the way's identity node (`w…` anchor). The OSM export carries no way-vertex node ids, so a relation cannot list the way's actual nodes without inventing synthetic ones; the way anchor keeps the observation attached to the way identity (and its vocabulary, see R6) with the observation applying to the whole way exactly as in [way-observations](../way-observations/spec.md) R2. This is a deliberate deviation from the original design wording ("members trace the way's complete node sequence"), chosen at implementation time.
- **Point observation:** a single member — the anchor node. The relation-member minimum relaxes to one; a point relation has no corridor area (`StreetPartArea` yields null below two members).
- Range changes are per observation: moving an observation's extent never moves another observation's extent.

### R3 — Cross-section key grammar `<type>.<side>.<aspect>`
- With the composed cross-section gone, the index segment loses its meaning and is removed. Structured aspect keys become three segments: `<type>.<side>.<aspect>`, e.g. `sidewalk.left.surface = asphalt` or `roadway.center.width = <2`.
- `side` stays one of `left`, `center`, `right`, relative to the parent way's direction of travel, inherited per relation from [relation-parent-direction](../relation-parent-direction/spec.md) — so the sides of two observations of the same element remain comparable even though they now live on different relations.
- Element identity is derived (same parent way, type and side with overlapping ranges), never stored. Nothing in validation, moderation or routing depends on the derivation.
- Detection stays shape-based as in [osm-aspect-naming](../osm-aspect-naming/spec.md): keys that parse are structured; near-grammar shapes (four or more segments with a side token in the second position, or three-segment shapes with a non-side middle segment) stay structured and are rejected with 422 as malformed rather than silently becoming ordinary tags.
- Catalog validation (type/aspect/value definitions, `aspect.` preference keys) continues unchanged from [street-part-aspects](../street-part-aspects/spec.md) R1/R2, evaluated against each observation relation's single tag.
- An approved observation relation is read-only for non-admins, replacing the former approved-structure lock of the composer: approval freezes the one observation.

### R4 — Editing becomes observation-centric
- The relation composer is replaced by an **observation editor**: pick a range along a way, then add one observation (an aspect row from the catalog or a custom key/value) per save. Every added observation becomes its own relation, even when the same range is reused for several observations ("surface", then "width", on the same stretch).
- The panel for a range lists all observation relations whose ranges match it, with their pending/approved state; each row edits exactly its own relation (and removing a row removes that relation only). Selecting any relation of the range shows them all, so parallel observations never disappear from the editor.
- A row that edits an existing observation keeps its element identity: its type and side selects are locked. Observing another element or side always adds a new row — and with it a new relation — never re-keys an existing observation.
- Editing an observation means editing its value or its range — never another observation's state.

### R5 — Visibility, approval and supersession per observation
- Unapproved observation relations are visible only to those who contributed to them — their creator and every editor holding a pending row on the relation — and to admins (who review the pending observations on the map); approved ones to everyone (including anonymous), otherwise mirroring today's per-tag rules.
- **Confirmations, not duplicates** (clarified 2026-12): saving an observation identical to another editor's *pending* one — same key/value over the same ordered member range — does not open a second relation; the save adds the saver's own `NodeGroupTag` row to the existing relation. The review queue shows one pending observation whose count is the number of confirming rows, and approving it once publishes it for all confirmers (supersession removes the sibling rows). Different values or ranges still open separate pending observations, and the approved-echo rule is unchanged.
- Admin approval publishes the one observation; admins still self-approve their own saves on that relation only.
- Supersession narrows to the same observation identity: approving an observation removes other observations with the **same key on the same range** (identical ordered members on the same parent way) — both unapproved competing values and the previously approved value, so approving a **correction** (same key, same range, different value) replaces the old approved observation instead of leaving two contradictory approved values. A same-key observation with a *different* range is never removed.
- Corrections of approved observations stay creatable: an approved aspect or whole-way key is offered again by the editor (wizard and suggestion dropdown), and saving a different value creates a new pending observation relation for review; an exact echo of the approved value stays an echo (no new observation).
- Approval no longer approves/locks anything but the observation's own relation (the former cross-section freeze per relation disappears with the composite).

### R6 — Point and whole-way observations become relations
- Observations are no longer persisted as node tags (`NodeTag`): the editor click-to-tag flow saves each observation as a relation. The `NodeTag` storage remains only for non-observation node metadata (names) where still needed.
- The controlled per-type way vocabulary of [way-observations](../way-observations/spec.md) R5 continues to restrict which keys can be observed on a way, now enforced when saving the whole-way observation relation; untyped or empty-vocabulary ways remain unobservable.
- Way markers keep functioning per way with observations: still visible only when at least one observation on that way is approved (per today's R3/R6 visibility). The marker position no longer comes from a remembered click position but from the observation relation itself (exact anchor open question).

### R7 — API and moderation
- `POST /api/node-groups` becomes a single-observation contract: members + `name` (optional metadata) + at most one tag (see R1). Updates allow changing the tag value and/or the member range of an existing observation relation; `DELETE /api/node-groups/{id}` removes one.
- Responses keep today's shape, with `tags`/`observations` now holding at most one entry per relation.
- Moderation lists one row per pending observation relation, with the number of confirming editors as the observation's count; the pending node-observation admin flow remains for pending node metadata (names). Approve/decline act on the one observation.
- The admin **update-vs-add mapping** of [aspect-observation-mapping](../aspect-observation-mapping/spec.md) is retired (there is no populated cross-section within a relation to map onto), and so is the [relation-merge](../relation-merge/spec.md) feature (a single-tag relation has no competing keys; overlaps between editors are resolved by per-observation approval and supersession).
- Translation proposals attach to the observation's own tag, as today: the relation save carries `translationLocale` and `translations` with the same shape and conflicts (HTTP 409) as node saves.

### R8 — Routing
- Corridor evaluation remains per relation and therefore becomes per observation: an approved aspect observation contributes its own corridor geometry (from its own range) with its single tag's value.
- Preference matching (`any_element` vs all-elements modes of [aspect-route-preferences](../../routing/aspect-route-preferences/spec.md)) reduces to the single observed value per corridor; an element's unobserved aspects no longer contribute alternatives — an observation's corridor matches only where its own value matches, except that a `no_alternative` corridor is clipped by alternative observations on other relations covering the same stretches (same type, observed value outside the values, on a side the matched relation does not observe the type on; see the 2026-11-26 implemented change in that spec).
- Route preference definitions, profile storage and labels are unchanged.

### R9 — Content reset, no migration
- Following the [osm-aspect-naming](../osm-aspect-naming/spec.md) precedent, all existing observation content is deleted instead of migrating multi-tag relations into single-tag ones: node groups, group tags, node tags, user-created local nodes and orphaned tags are removed as part of the implementing change; static OSM provider nodes are preserved.
- No migration for the grammar either: obsolete four-segment keys vanish with the content reset, and fresh content is collected under the new grammar and flows.

## Superseded specs (once implemented)

- [editor-observations](../editor-observations/spec.md) — the click-to-tag flow's persistence (observations as node tags, R3–R6) moves to observation relations; the panel/visibility/translation mechanics carry over.
- [way-observations](../way-observations/spec.md) — whole-way observations become one relation per observation tracing the way (R2, R3).
- [street-part-aspects](../street-part-aspects/spec.md) — the composed cross-section within one relation, its index grammar and the composer are replaced by per-observation relations with the `<type>.<side>.<aspect>` grammar (R1–R3).
- [aspect-observation-mapping](../aspect-observation-mapping/spec.md) — retired entirely (R7).
- [relation-merge](../relation-merge/spec.md) — retired entirely (R7).
- [relation-parent-direction](../relation-parent-direction/spec.md) and [aspect-route-preferences](../../routing/aspect-route-preferences/spec.md) keep their mechanics; only their inputs change (one observation per relation).

## Acceptance criteria

- **AC1 (R1):** Given an editor adds `surface=asphalt` and `width=2` as two observations for the same picked range, two relations exist afterwards, each carrying exactly one tag.
- **AC2 (R2):** Given `surface=asphalt` observed from way node A to B and `width=2` from B to C, both observations persist with their own ranges; changing or deleting one leaves the other's range untouched.
- **AC3 (R1/R7):** Given a save request for one relation with two tags, the backend rejects it with 422 and nothing is stored.
- **AC4 (R3):** Given the new grammar, `sidewalk.left.surface=asphalt` saves; the obsolete indexed shape `sidewalk.left.1.surface` is rejected as malformed with 422.
- **AC5 (R2/R6):** Given a point observation, a one-member relation saves and renders without a corridor area; a zero-member observation save is rejected.
- **AC6 (R6):** Given a way observation relation anchored on a way without a `highway` tag (or with an empty vocabulary), saving any key is rejected (vocabulary rule unchanged).
- **AC7 (R5):** An editor's unapproved observation is invisible to other editors (admins see it for review on the map); after an admin approves it, everyone sees it. Approving `surface=asphalt` on range A–B removes another editor's pending `surface=*` only if its range is also exactly A–B; a pending `surface=paving_stones` on B–C survives.
- **AC8 (R7):** The admin pending list shows one row per pending observation; approve/decline publish or remove exactly that observation; no mapping-target select and no merge action exist anymore.
- **AC9 (R8):** A preference matches a route corridor only within the range of the approving observation whose value matches an approved observation's value on that corridor.
- **AC10 (R9):** After the content reset, no multi-tag relations or four-segment aspect keys exist; fresh saves only appear under the new contract.

## Open questions / assumptions

- **Marker anchor for whole-way observations** — resolved at implementation: the single anchor member carries the clicked position, and the map draws a point-observation marker at the anchor (`nodeGroupLayer`); the way itself keeps its basemap rendering.
- **Parallel same-side elements** — with the index gone, two same-type, same-side elements can only be told apart by disjoint ranges. That is judged sufficient (two overlapping same-type elements on one side are physically implausible); the alternative grammar `<type>.<side>.<index>.<aspect>` with a per-way element ordinal remains a fallback if practice disproves this assumption.
- **Element grouping for display** — whether the panel/groups view should visually group derived elements (same type/side, overlapping ranges) is open; not required for moderation or routing.
- **Multiple pending observations of an element** — with ranges as identity, two editors can hold different pending values for the same key on overlapping (but not identical) ranges; both surface for review and both can be approved. Assumed acceptable; revisit if reviews get noisy.
- **`NodeTag` retention scope** — node tags remain for node metadata (names); observation editors no longer produce observation node tags, but the backend API still accepts node tag writes (names) as before. Fully retiring `NodeTag` observation storage server-side is a later cleanup.
- **Layout of grouped value rows** — the composer still groups a drafted element's aspect values on one row (type/side selects per element); every value still saves as its own relation. Two rows of the same type and side are possible but have no distinct meaning.

## Verification (2026-11-25)

- **Passed — parallel-observation regression (user report: adding `cycleway.right.width` after `cycleway.left.width` made the left observation vanish):** root causes were the relation panel loading only the selected relation's observation, and unlocked type/side selects re-keying an existing observation. Fixed by the range-scoped panel and the identity lock of R4; covered by `check-map-editing.mjs` (two observation relations over one range both list in the editor, sides locked, an unchanged save echoes exactly both relations and deletes nothing) and re-verified with `npm run build`, the full frontend check set and the backend suite (148 tests, 1134 assertions).
- **Passed — backend suite** (`docker compose exec -T php vendor/bin/phpunit`): 148 tests, 1134 assertions. Rewritten/new: `NodeGroupControllerTest` (single-tag contract, point-observation relation, member replacement, approved-freeze 422), `MapEditingTest` (one observation = one relation over shared ranges, grammar and near-grammar rejection, retired values and catalog failure, whole-way vocabulary on anchored relations, routing matching the single observed value), `TagApprovalCleanupTest` (supersession only on the identical range, including across relations). `lint:container` and `lint:twig` pass.
- **Retired:** `AspectObservationMappingTest` and `RelationMergeTest` deleted with their services.
- **Passed — frontend build:** `npm run build` (vue-tsc + Vite).
- **Passed — browser checks:** `check-map-editing.mjs` (rewritten: way observation as anchored relation, one observation = one relation over the same range, per-observation editing, approval lock, EN/DE labels), `check-node-creation.mjs` (updated: name-only relations, point observations on placement, incomplete-draft alert gating; this check was previously red on the unmodified `refactoring` commit and now passes), `check-node-relation.mjs`, `check-relation-approval-color.mjs`, `check-node-selection.mjs`, `check-direction-arrows.mjs`, `check-custom-node-visibility.mjs`, `check-deep-link.mjs`.
- **Passed — content reset (AC10):** `doctrine:migrations:migrate` applied `Version20261125120000`; the database shows zero node groups, group/node tags, indexed aspect keys, aspect priorities and local nodes afterwards.
- **Pre-existing failures, unrelated:** `check-routing.mjs` (navigation status text) fails identically on the unmodified HEAD; `tag-translations.test.mjs` (Node ESM directory import) is the long-documented pre-existing failure. `check-node-editing.mjs`, `check-osm-render.mjs` and `check-square-selection.mjs` are live checks against a `:5199` dev server with real backend data and were not run; the live node-editing flow would need its `/api/nodes` expectations updated for observation relations.
- **Not verified:** a routed request against a live GraphHopper for corridor matching (covered by the suite's area evaluation), and an admin walkthrough of the review screens beyond their rendered markup assertions.

## Planned follow-ups

- Live-check updates for `check-node-editing.mjs` (point observations now save as relations over `/api/node-groups`, not `/api/nodes`).
- Decide whether the backend should reject observation-shaped node tag writes on `/api/nodes` (open question: `NodeTag` retention scope).
- Element display grouping in the panel (open question above).
