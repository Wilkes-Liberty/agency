---
section: Fixed
---
Refuse migration copier callbacks that lose or replace transaction scopes
before writing lineage, progress or evidence. Retained savepoints roll back
with their batch, and a lost caller transaction cannot receive new failure
receipts. Existing interrupted-run resume behavior remains available.
