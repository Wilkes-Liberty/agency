---
section: Changed
---
Widen native activity summaries and occurrence seconds to preserve full source
text and four-digit UTC years. The installed upgrade keeps existing current and
revision values unchanged, including nulls and pre-1970 timestamps. Occurrence
values now use signed 64-bit integer storage instead of the core timestamp field.
