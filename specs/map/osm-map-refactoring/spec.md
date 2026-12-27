# OsmMap component refactoring

**Status:** Planned. Structural refactoring of the as-built map component; no behavior change.
**Code (before):** `src/components/OsmMap.vue` (955 lines), consumer `src/views/HomeView.vue`
**Related:** [Flensburg basemap](../flensburg-map/spec.md), [Editor observations](../../map-editing/editor-observations/spec.md), [Relation parent direction](../../map-editing/relation-parent-direction/spec.md), [Observation relations](../../map-editing/observation-relations/spec.md)

## Problem / intent

`OsmMap.vue` holds seven unrelated responsibilities in one file: Leaflet map lifecycle, layer orchestration, selection and focus logic, the node-creation batch (placement, parent chaining, save), routing status, geolocation, and control UI. The file is hard to read and risky to change. The refactoring splits it into single-responsibility units — child components and composables — in their own files and subfolders, following the `nodeTagPanel` folder precedent.

## Scope

- In scope: `OsmMap.vue` and its direct extraction; the import in `HomeView.vue`; code-path references in as-built specs.
- Out of scope: `src/map/*` layer classes, stores, `NodeTagPanel`, backend, any behavior change.

## Requirements

### R1 — Component split into single-responsibility units

Target structure under `src/components/osmMap/`:

- `OsmMap.vue` — thin composition root; owns the map instance; wires composables and child components; keeps the public API.
- `types.ts` — shared types (`PendingNode`).
- `lib/streetLine.ts` — pure helpers: `streetLineFor`, `countWayParents`, `nodeParentKey`, `withNameTag`.
- `composables/useMapInit.ts` — Leaflet map lifecycle: map creation, canvas renderer, bounds lock, tile layer, `previewCenter` view, keydown handler, teardown.
- `composables/useMapLayers.ts` — layer registry (OSM features, node groups, user nodes, pending nodes, routing), render order, debounced re-render, store watches, auth-triggered reloads.
- `composables/useMapSelection.ts` — selection state (`selectedProviderNodeId`, `selectedGroupId`), `clearSelection`, `selectRelation`, `focusSelection`, drawer-height strip math.
- `composables/useNodeCreation.ts` — creation batch state machine: mode toggles, pending placement, parent-conflict check, `acceptBatch`, `finishBatch`, `abortCreation`, the `creation` computed.
- `composables/useBatchSave.ts` — batch commit `savePendingNodes`, split into named steps (save nodes, order members, save observation relations, anchor selection).
- `composables/useRouteInfo.ts` — `routeSummary`, `routeWarnings`, routing/create mode toggling and their mutual exclusion.
- `controls/MapControls.vue` — routing and create toggle buttons, section hint, routing status/summary/warning paragraphs.
- `controls/DrawControls.vue` — accept/cancel buttons of the drawing step.
- `controls/LocateButton.vue` — locate button; emits `locate`, holds no geolocation state.

Each unit has exactly one of these responsibilities.

### R2 — Public API unchanged

- Props (`previewCenter`), events (`status`, `edit-node`, `deselect-node`, `edit-relation`, `deselect-relation`) and the exposed API (`clearSelection`, `selectRelation`, `creation`, `savePendingNodes`, `abortCreation`) keep name and shape.
- `HomeView.vue` changes only the import path.
- As-built specs keep accurate `Code:` lines (updated paths).

### R3 — Observable behavior unchanged

- All map behavior (selection, creation batch, routing, geolocation, rendering order, debouncing, deep-link preview) works exactly as before.

### R4 — Dependencies point inward (DIP/ISP)

- `lib/` files import neither Vue nor Pinia; street-line helpers receive geometry/name/endpoint accessors, like `chainStreetWays` already does.
- `controls/` components receive only the props they need and emit events; they import no stores.
- New layers or controls are added by registering them, not by editing render sequence logic (OCP).
- All layers conform to the common render/destroy interface, so the registry treats them uniformly (LSP).

### R5 — Old code removed

- `src/components/OsmMap.vue` is deleted after the split; no logic is duplicated between old and new files; internal dead aliases (for example `clearPendingNodes`) are dropped.

## Allowed internal cleanups

User-approved; must not change observable behavior:

- Split `savePendingNodes` into named steps; resolve the duplicated `input.translations.find` lookup.
- Type the map instance and layer references consistently (refs or explicit types instead of loose module-level `let`).
- Drop the `clearPendingNodes` alias.

## Acceptance criteria

- **AC1 (R1, R5):** Every file listed in R1 exists; `OsmMap.vue` is a thin root (target under ~150 lines); the old `src/components/OsmMap.vue` is gone.
- **AC2 (R2):** `HomeView.vue` works unchanged except for the import path; exposed API names and shapes are identical.
- **AC3 (R3):** `npm run build` (vue-tsc + vite) passes; the check scripts listed in Verification pass at least as well as their HEAD baseline.
- **AC4 (R4):** `lib/streetLine.ts` imports no Vue/Pinia module; `controls/*.vue` import no store.
- **AC5 (R5):** `grep -rn "components/OsmMap.vue"` over `src` returns nothing; spec `Code:` lines point to the new folder.

## Verification

- Baseline first on HEAD: `npm run build`; with the dev stack running, the Playwright check scripts `check-node-creation`, `check-node-selection`, `check-map-editing`, `check-node-relation`, `check-direction-arrows`, `check-custom-node-visibility`, `check-deep-link`, `check-osm-render`, `check-relation-approval-color` (they need the dev server; `check-routing` has a documented pre-existing failure — compare, do not fix here).
- Re-run the same set after the refactoring; results must match the baseline.
- Manual pass: anonymous browsing, node selection, create batch with parent conflict, routing, locate button.

## Open questions / assumptions

- Assumption: folder name `osmMap` follows the `nodeTagPanel` camelCase precedent.
- Assumption: the current uncommitted backend changes stay untouched.
