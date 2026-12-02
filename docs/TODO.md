# TODO

## Coverage and search
- [x] Constant-memory import: CSV rows stream into `cnefe_staging` and are merged in
  SQL (Limeira: 128 MB → 8 MB), so a city of any size fits.
- [x] Import every Brazilian city: `bin/import-cnefe.php --state SP` or `--all`,
  resumable (skips cities already imported) and going on past failures.
- [ ] Faster merge: group by an integer or binary street key instead of the collated
  `VARCHAR` columns, which dominate the import time.
- [ ] **Fast autocomplete in big cities** with full-text search (MySQL `FULLTEXT` with
  the `ngram` parser, or a trigram index), scoring only the candidates it returns.
- [ ] **Real routes beyond Limeira**: clip several cities into the OSRM map, or
  preprocess the whole Brazil extract (~2 GB) on a machine with more RAM.

## API
- [x] Route geometry, to draw the real path on a map (`include_geometry`).
- [ ] Multiple stops in one request (A → B → C).
- [ ] Accept `lat`/`lng` without the address fields.
- [ ] Reverse geocoding (nearest known address for a point).

## Operations
- [ ] Rotate the application log (`storage/logs/error_logs.log`).
