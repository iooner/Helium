-- Dernier appel reçu par un service, à la minute près. NULL : jamais appelé.
ALTER TABLE sites ADD COLUMN last_call_at BIGINT;
UPDATE sites SET last_call_at = (
    SELECT MAX(c.hour) FROM hit_counts c JOIN paths p ON p.id = c.path_id WHERE c.site_id = sites.id AND p.is_event = 4
);
