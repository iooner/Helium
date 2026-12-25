-- Appels montrés par la cascade. Remplie seulement pendant qu'elle est ouverte, puis effacée après 15 minutes.
CREATE TABLE recent_calls (
    id {{id}},
    site_id BIGINT NOT NULL REFERENCES sites (id) ON DELETE CASCADE,
    path_id BIGINT NOT NULL,
    program_id BIGINT,
    country TEXT,
    created_at BIGINT NOT NULL
);
CREATE INDEX recent_calls_created ON recent_calls (created_at);
