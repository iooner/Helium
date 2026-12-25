-- Schéma commun à SQLite et PostgreSQL. {{id}} devient la clé auto-incrémentée de la base,
-- {{without_rowid}} évite à SQLite de stocker deux fois la clé.
-- path_id et campaign_id n'ont pas de clé étrangère : la suppression d'un site, déjà en cascade par site_id,
-- parcourrait sinon toutes les tables pour chaque page.
-- Dates : secondes Unix (BIGINT). Jours : 'AAAA-MM-JJ' dans le fuseau configuré.

-- Comptes et configuration

CREATE TABLE accounts (
    id {{id}},
    name TEXT NOT NULL,
    created_at BIGINT NOT NULL
);

CREATE TABLE users (
    id {{id}},
    account_id BIGINT NOT NULL REFERENCES accounts (id) ON DELETE CASCADE,
    email TEXT NOT NULL UNIQUE,
    password_hash TEXT NOT NULL,
    role TEXT NOT NULL,
    created_at BIGINT NOT NULL
);

CREATE TABLE sites (
    id {{id}},
    account_id BIGINT NOT NULL REFERENCES accounts (id) ON DELETE CASCADE,
    code TEXT NOT NULL UNIQUE,
    domain TEXT NOT NULL UNIQUE,
    settings TEXT NOT NULL DEFAULT '{}',
    retention_days INTEGER NOT NULL DEFAULT 30,
    created_at BIGINT NOT NULL
);

-- Réglages internes de l'installation : cron_token, call_secret, geoip_edition, ignore_errors, cascade_until.
CREATE TABLE settings (
    name TEXT PRIMARY KEY,
    value TEXT NOT NULL
);

-- Échecs de connexion récents. source : hash salé de l'adresse, jamais l'adresse elle-même.
CREATE TABLE login_failures (
    source TEXT NOT NULL,
    created_at BIGINT NOT NULL
);
CREATE INDEX login_failures_source ON login_failures (source);

-- Références dédoublonnées

-- is_event : valeur de PathKind (page, événement, lien sortant, téléchargement, appel).
-- status : dernier code HTTP connu de la page, 0 s'il est inconnu.
-- base_id : page (/) dont cette adresse est une variante, par ses paramètres ou son ancre (/?page=2, /#lieu).
CREATE TABLE paths (
    id {{id}},
    site_id BIGINT NOT NULL REFERENCES sites (id) ON DELETE CASCADE,
    path TEXT NOT NULL,
    title TEXT NOT NULL DEFAULT '',
    is_event SMALLINT NOT NULL DEFAULT 0,
    status INTEGER NOT NULL DEFAULT 0,
    base_id BIGINT,
    UNIQUE (site_id, path, is_event)
);
CREATE INDEX paths_base ON paths (base_id);

-- scheme : link, campaign ou engine
CREATE TABLE refs (
    id {{id}},
    ref TEXT NOT NULL,
    scheme TEXT NOT NULL,
    UNIQUE (ref, scheme)
);

CREATE TABLE browsers (
    id {{id}},
    name TEXT NOT NULL,
    version TEXT NOT NULL DEFAULT '',
    UNIQUE (name, version)
);

CREATE TABLE systems (
    id {{id}},
    name TEXT NOT NULL,
    version TEXT NOT NULL DEFAULT '',
    UNIQUE (name, version)
);

CREATE TABLE campaigns (
    id {{id}},
    site_id BIGINT NOT NULL REFERENCES sites (id) ON DELETE CASCADE,
    name TEXT NOT NULL,
    UNIQUE (site_id, name)
);

-- Plages d'IP publiques vers pays. Bornes au format de GeoIp::key().
CREATE TABLE geo_ranges (
    ip_from TEXT PRIMARY KEY,
    ip_to TEXT NOT NULL,
    country TEXT NOT NULL
){{without_rowid}};

-- Collecte

CREATE TABLE salts (
    day TEXT PRIMARY KEY,
    salt TEXT NOT NULL
);

CREATE TABLE sessions (
    hash TEXT PRIMARY KEY,
    site_id BIGINT NOT NULL REFERENCES sites (id) ON DELETE CASCADE,
    session_id TEXT NOT NULL,
    last_seen BIGINT NOT NULL,
    seen_paths TEXT NOT NULL DEFAULT '[]',
    pages INTEGER NOT NULL DEFAULT 0 -- pages différentes vues
);
CREATE INDEX sessions_last_seen ON sessions (last_seen);

CREATE TABLE hits (
    id {{id}},
    site_id BIGINT NOT NULL REFERENCES sites (id) ON DELETE CASCADE,
    path_id BIGINT NOT NULL,
    ref_id BIGINT REFERENCES refs (id),
    session_id TEXT NOT NULL,
    first_visit SMALLINT NOT NULL, -- première visite de cette adresse dans la session
    first_page SMALLINT, -- première visite de la page, toutes variantes confondues ; NULL vaut first_visit
    new_session SMALLINT NOT NULL, -- premier hit de la session
    engaged SMALLINT, -- ouvre la deuxième page de la session, qui n'est donc plus un rebond
    browser_id BIGINT REFERENCES browsers (id),
    system_id BIGINT REFERENCES systems (id),
    campaign_id BIGINT,
    width INTEGER,
    country TEXT,
    language TEXT,
    day TEXT NOT NULL,
    created_at BIGINT NOT NULL
);
CREATE INDEX hits_site_created ON hits (site_id, created_at);

-- Avancement de l'agrégation : dernier hit compté et heure du dernier passage.
CREATE TABLE jobs (
    name TEXT PRIMARY KEY,
    last_id BIGINT NOT NULL,
    ran_at BIGINT NOT NULL
);
INSERT INTO jobs (name, last_id, ran_at) VALUES ('aggregate', 0, 0);

-- Agrégats lus par le dashboard. Dimension inconnue : 0 pour un identifiant, '' pour un texte.
--   uniques : visiteurs de l'adresse. page_uniques : les mêmes sans ceux qui ont déjà vu une autre variante de la page ;
--   NULL vaut uniques. engaged : sessions sans rebond, NULL si inconnu. entries : sessions commencées sur la page.
--   La somme des entries d'un site donne donc ses visiteurs, sans compter deux fois ceux qui lisent plusieurs pages.
-- La date précède path_id dans les clés pour servir aussi les lectures par site et période.

CREATE TABLE hit_counts (
    site_id BIGINT NOT NULL REFERENCES sites (id) ON DELETE CASCADE,
    hour BIGINT NOT NULL,
    path_id BIGINT NOT NULL,
    total BIGINT NOT NULL,
    uniques BIGINT NOT NULL,
    page_uniques BIGINT,
    entries BIGINT NOT NULL,
    engaged BIGINT,
    PRIMARY KEY (site_id, hour, path_id)
);

CREATE TABLE ref_stats (
    site_id BIGINT NOT NULL REFERENCES sites (id) ON DELETE CASCADE,
    day TEXT NOT NULL,
    path_id BIGINT NOT NULL,
    ref_id BIGINT NOT NULL,
    uniques BIGINT NOT NULL,
    page_uniques BIGINT,
    entries BIGINT NOT NULL,
    PRIMARY KEY (site_id, day, path_id, ref_id)
);

CREATE TABLE browser_stats (
    site_id BIGINT NOT NULL REFERENCES sites (id) ON DELETE CASCADE,
    day TEXT NOT NULL,
    path_id BIGINT NOT NULL,
    browser_id BIGINT NOT NULL,
    uniques BIGINT NOT NULL,
    page_uniques BIGINT,
    entries BIGINT NOT NULL,
    PRIMARY KEY (site_id, day, path_id, browser_id)
);

CREATE TABLE system_stats (
    site_id BIGINT NOT NULL REFERENCES sites (id) ON DELETE CASCADE,
    day TEXT NOT NULL,
    path_id BIGINT NOT NULL,
    system_id BIGINT NOT NULL,
    uniques BIGINT NOT NULL,
    page_uniques BIGINT,
    entries BIGINT NOT NULL,
    PRIMARY KEY (site_id, day, path_id, system_id)
);

CREATE TABLE campaign_stats (
    site_id BIGINT NOT NULL REFERENCES sites (id) ON DELETE CASCADE,
    day TEXT NOT NULL,
    path_id BIGINT NOT NULL,
    campaign_id BIGINT NOT NULL,
    uniques BIGINT NOT NULL,
    page_uniques BIGINT,
    entries BIGINT NOT NULL,
    PRIMARY KEY (site_id, day, path_id, campaign_id)
);

CREATE TABLE location_stats (
    site_id BIGINT NOT NULL REFERENCES sites (id) ON DELETE CASCADE,
    day TEXT NOT NULL,
    path_id BIGINT NOT NULL,
    country TEXT NOT NULL,
    uniques BIGINT NOT NULL,
    page_uniques BIGINT,
    entries BIGINT NOT NULL,
    PRIMARY KEY (site_id, day, path_id, country)
);

CREATE TABLE language_stats (
    site_id BIGINT NOT NULL REFERENCES sites (id) ON DELETE CASCADE,
    day TEXT NOT NULL,
    path_id BIGINT NOT NULL,
    language TEXT NOT NULL,
    uniques BIGINT NOT NULL,
    page_uniques BIGINT,
    entries BIGINT NOT NULL,
    PRIMARY KEY (site_id, day, path_id, language)
);

-- width : borne basse de la tranche de largeur, -1 si inconnue
CREATE TABLE size_stats (
    site_id BIGINT NOT NULL REFERENCES sites (id) ON DELETE CASCADE,
    day TEXT NOT NULL,
    path_id BIGINT NOT NULL,
    width INTEGER NOT NULL,
    uniques BIGINT NOT NULL,
    page_uniques BIGINT,
    entries BIGINT NOT NULL,
    PRIMARY KEY (site_id, day, path_id, width)
);
