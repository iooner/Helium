-- Programmes qui appellent un service : nom et version majeure, comme « curl 8 ».
CREATE TABLE programs (
    id {{id}},
    site_id BIGINT NOT NULL REFERENCES sites (id) ON DELETE CASCADE,
    name TEXT NOT NULL,
    UNIQUE (site_id, name)
);

-- Pour un appel, uniques compte les appels et entries vaut 0, ici comme dans location_stats : il n'a pas de visiteur.
CREATE TABLE program_stats (
    site_id BIGINT NOT NULL REFERENCES sites (id) ON DELETE CASCADE,
    day TEXT NOT NULL,
    path_id BIGINT NOT NULL,
    program_id BIGINT NOT NULL,
    uniques BIGINT NOT NULL,
    page_uniques BIGINT,
    entries BIGINT NOT NULL,
    PRIMARY KEY (site_id, day, path_id, program_id)
);
