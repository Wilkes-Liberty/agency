---
section: Fixed
---
Clean-origin planning no longer refuses after a cold `cache_config` bin. `agency:origin-plan` and `agency:origin-qualify` load every compared configuration object before the PostgreSQL `REPEATABLE READ, READ ONLY` snapshot, so a cache miss cannot `INSERT` inside that transaction.
