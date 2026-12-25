### Added

- **Streaming export.** `OutboundExporter::stream()` returns the same stores as `export()` with the rows as generators, so a product can write an export of any size without holding it in memory. `export()` keeps its result and still needs memory for every row.
