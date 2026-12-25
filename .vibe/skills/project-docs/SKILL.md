---
name: project-docs
description: Load this skill at the start of every session and every task in this repository (AccessApp), before reading or writing any code. It points to the project's reference documentation in notes/ that must be read first, so work builds on the documented architecture instead of re-deriving it.
---

# Project documentation first

Before doing any work in this repository, read the project documentation in `notes/`:

1. **Always read `notes/tag-system.md`** — the reference for the custom tag/observation
   system: storage entities, the one-observation-per-relation model, the structured key
   grammar (`<type>.<side>.<aspect>`), both catalogs
   (`backend/config/way-observation-vocabulary.json`, `backend/config/aspect-catalog.json`),
   OSM naming rules, translations, and routing consumption. Any task touching tags,
   observations, aspects, cross-sections, catalogs, moderation or routing must be based
   on this file, not on guesses or on examples in older specs (historical specs keep
   superseded grammars as records — see the warnings in the doc).
2. **Skim the other notes** (`notes/osm-datastructure.md`, `notes/datastructure.md` —
   partly outdated, tag-system.md supersedes it, `notes/difficult-aspects-of-osm-adat.md`)
   and the relevant specs in `specs/` when the task touches their topic. Specs are the
   source of truth; the notes summarize them.

When the work changes any documented behavior (grammar, catalogs, entities, approval or
routing semantics), update `notes/tag-system.md` in the same change so the documentation
stays accurate for future sessions.
