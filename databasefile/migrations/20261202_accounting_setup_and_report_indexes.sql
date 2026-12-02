-- Indexes for setup readiness and ledger based financial statements.
SET @ddl := 'CREATE INDEX idx_journal_entry_date_id ON journal_entries (entry_date, id)';
SET @sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='journal_entries' AND INDEX_NAME='idx_journal_entry_date_id')=0,@ddl,'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @ddl := 'CREATE INDEX idx_journal_source_id ON journal_entries (source_module, source_id)';
SET @sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='journal_entries' AND INDEX_NAME='idx_journal_source_id')=0,@ddl,'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @ddl := 'CREATE INDEX idx_journal_items_entry_type ON journal_entry_items (entry_id, type)';
SET @sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='journal_entry_items' AND INDEX_NAME='idx_journal_items_entry_type')=0,@ddl,'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;
