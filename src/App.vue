<template>
  <RouterView />
</template>

<style>
/* The observation panel covers most of the screen so the editor has room;
   the drawer body scrolls independently and its height stays adjustable
   with the drag handle (DrawerResizeHandle persists the choice as
   --map-editor-height). */
.p-drawer.map-editor.p-component {
  width: 100%;
  height: var(--map-editor-height, 75dvh);
  max-height: var(--map-editor-height, 75dvh);
  border-radius: 1rem 1rem 0 0;
}

/* The mobile panel stays compact: small headings, small controls. */
.map-editor .p-drawer-header {
  padding: 0.375rem max(1rem, env(safe-area-inset-right)) 0.375rem max(1rem, env(safe-area-inset-left));
  flex-shrink: 0;
}

.map-editor .p-drawer-header .p-drawer-title,
.map-editor .panel-title {
  font-size: 0.8125rem;
  font-weight: 600;
}

/* The breadcrumb header line: parent name > current node name, one line. */
.map-editor .panel-title {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.map-editor .p-drawer-header .p-button {
  width: 1.75rem;
  height: 1.75rem;
}

.map-editor .p-drawer-content {
  min-height: 0;
  overflow-y: auto;
  overscroll-behavior: contain;
  padding: 0.5rem max(1rem, env(safe-area-inset-right)) 0.5rem max(1rem, env(safe-area-inset-left));
  font-size: 0.75rem;
}

.map-editor .p-drawer-footer {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  align-items: center;
  gap: 0.375rem;
  padding: 0.375rem max(1rem, env(safe-area-inset-right)) max(0.375rem, env(safe-area-inset-bottom)) max(1rem, env(safe-area-inset-left));
}

.map-editor .p-drawer-footer .p-button {
  font-size: 0.75rem;
  padding: 0.3125rem 0.625rem;
}

.observation-primary-action {
  --p-button-primary-background: var(--p-primary-700);
  --p-button-primary-border-color: var(--p-primary-700);
  --p-button-primary-color: var(--p-surface-0);
  --p-button-primary-hover-background: var(--p-primary-800);
  --p-button-primary-hover-border-color: var(--p-primary-800);
  --p-button-primary-hover-color: var(--p-surface-0);
  --p-button-primary-active-background: var(--p-primary-900);
  --p-button-primary-active-border-color: var(--p-primary-900);
  --p-button-primary-active-color: var(--p-surface-0);
}

.map-editor .p-drawer-footer .save-error {
  flex-basis: 100%;
  margin: 0;
  font-size: 0.75rem;
}

/* Inputs follow the compact panel scale. */
.map-editor .p-inputtext,
.map-editor .p-select {
  font-size: 0.75rem;
}

.map-editor .p-inputtext {
  padding: 0.3125rem 0.5rem;
}

/* Full-screen app: no default body margin, and the view chain fills the
   viewport so the map can size itself from the root down. */
html,
body,
#app {
  height: 100%;
  margin: 0;
  /* Keep native UA rendering (form controls, scrollbars) light too. */
  color-scheme: light;
}

body {
  font-family:
    system-ui,
    -apple-system,
    'Segoe UI',
    Roboto,
    'Helvetica Neue',
    Arial,
    sans-serif;
}
</style>
