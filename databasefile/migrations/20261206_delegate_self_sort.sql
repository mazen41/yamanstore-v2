-- Delegate self-sort: delegates sort their own lines, so the sorting log needs
-- to record a delegate actor (no admin user). Run once on each database.
-- Existing log rows keep actor_type = 'admin'.

ALTER TABLE delegate_sorting_log
    MODIFY admin_user_id INT(11) NULL,
    ADD COLUMN actor_type VARCHAR(16) NOT NULL DEFAULT 'admin' AFTER action;
