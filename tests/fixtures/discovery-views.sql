-- Run only in an empty test database, inside a rolled-back transaction.
CREATE SCHEMA gui;
CREATE TABLE resources (id bigint PRIMARY KEY, state text);
CREATE TABLE metadata (id bigint, property text, value text, lang text);
CREATE TABLE relations (id bigint, property text, target_id bigint);
INSERT INTO resources SELECT i, CASE WHEN i = 5 THEN 'deleted' ELSE 'active' END FROM generate_series(1, 7) i;
INSERT INTO metadata SELECT id, 'acl', 'public', '' FROM resources WHERE id NOT IN (4, 7);
INSERT INTO metadata SELECT id, 'https://vocabs.acdh.oeaw.ac.at/schema#hasTag', 'Archives', 'en'
    FROM resources WHERE id <= 5;
INSERT INTO metadata VALUES
    (4, 'https://vocabs.acdh.oeaw.ac.at/schema#hasSubject', 'Private', 'en'),
    (5, 'https://vocabs.acdh.oeaw.ac.at/schema#hasSubject', 'Deleted', 'de'),
    (1, 'https://vocabs.acdh.oeaw.ac.at/schema#hasSubject', 'Café', 'en'),
    (6, 'http://www.w3.org/1999/02/22-rdf-syntax-ns#type', 'http://www.w3.org/2004/02/skos/core#Concept', ''),
    (7, 'http://www.w3.org/1999/02/22-rdf-syntax-ns#type', 'http://www.w3.org/2004/02/skos/core#Concept', ''),
    (6, 'http://www.w3.org/2004/02/skos/core#prefLabel', 'Letters', 'en'),
    (6, 'http://www.w3.org/2004/02/skos/core#altLabel', 'Briefe', 'de'),
    (6, 'http://www.w3.org/2004/02/skos/core#prefLabel', 'Lettres', 'fr'),
    (7, 'http://www.w3.org/2004/02/skos/core#prefLabel', 'Hidden', 'de'),
    (7, 'http://www.w3.org/2004/02/skos/core#prefLabel', 'Letters', 'en');
INSERT INTO relations SELECT id, 'https://vocabs.acdh.oeaw.ac.at/schema#hasCategory', 6
    FROM resources WHERE id <= 5;
INSERT INTO relations VALUES (1, 'https://vocabs.acdh.oeaw.ac.at/schema#hasLanguage', 7);

CREATE MATERIALIZED VIEW gui.usage_raw AS (
    SELECT DISTINCT
        id,
        regexp_replace(property, '^.*#', '') AS property,
        value AS label,
        lang,
        null::bigint AS concept_id
    FROM metadata
    WHERE property IN (
        'https://vocabs.acdh.oeaw.ac.at/schema#hasSubject',
        'https://vocabs.acdh.oeaw.ac.at/schema#hasTag'
    )
  UNION ALL
    SELECT
        r.id,
        regexp_replace(r.property, '^.*#', '') AS property,
        m2.value AS label,
        m2.lang,
        r.target_id as concept_id
    FROM
        metadata m1
        JOIN metadata m2 USING (id)
        JOIN relations r ON r.target_id = m1.id
    WHERE
        m1.property = 'http://www.w3.org/1999/02/22-rdf-syntax-ns#type'
        AND substr(m1.value, 1, 1000) = 'http://www.w3.org/2004/02/skos/core#Concept'
        AND m2.property IN (
            'http://www.w3.org/2004/02/skos/core#prefLabel',
            'http://www.w3.org/2004/02/skos/core#altLabel'
        )
        AND r.property LIKE 'https://vocabs.acdh.oeaw.ac.at/schema#%'
);

CREATE MATERIALIZED VIEW gui.terms AS (
    SELECT
        row_number() OVER () AS id,
        label,
        lang,
        regexp_replace(
            normalize(
                replace(
                    translate(
                        lower(trim(label)),
                        'äöü', 'aou'
                    ),
                    'ß', 'ss'),
                NFD
            ),
            '[\u0300-\u036f]', '', 'g'
        ) AS normalized,
        record_count
    FROM (
        SELECT label, lang, count(*) AS record_count
        FROM gui.usage_raw
        GROUP BY 1, 2
    ) t
);
CREATE INDEX terms_pkey ON gui.terms(id);
CREATE INDEX terms_normalized_idx ON gui.terms(normalized);
CREATE INDEX terms_label_lang_idx ON gui.terms(label, lang);

CREATE MATERIALIZED VIEW gui.usage AS (
    SELECT
        t.id AS term_id,
        u.id AS record,
        property
    FROM
        gui.usage_raw u
        JOIN gui.terms t USING (label, lang)
);
CREATE INDEX usage_pkey ON gui.usage (term_id, record, property);
CREATE INDEX usage_record ON gui.usage (record);

CREATE MATERIALIZED VIEW gui.related AS (
    WITH
        bounded AS (
            SELECT record FROM gui.usage GROUP BY 1 HAVING count(*) > 1
        ),
        related AS (
            SELECT a.term_id AS a, b.term_id AS b, count(*) AS shared_records
            FROM
                bounded
                JOIN gui.usage a USING (record)
                JOIN gui.usage b USING (record)
            WHERE a.term_id < b.term_id
            GROUP BY 1, 2
            HAVING count(*) > 2
        )
        SELECT
            r.a,
            r.b,
            r.shared_records,
            shared_records::double precision / least(ta.record_count, tb.record_count)
        FROM
            related r
            JOIN gui.terms ta ON r.a = ta.id
            JOIN gui.terms tb ON r.b = tb.id
);
CREATE INDEX related_pkey ON gui.related(a, b);
CREATE INDEX related_b_idx ON gui.related(b);

CREATE MATERIALIZED VIEW gui.aliases AS (
    WITH concepts as (
        SELECT DISTINCT concept_id, label, lang
        FROM gui.usage_raw
        WHERE concept_id IS NOT NULL
    )
    SELECT DISTINCT ta.id AS a, tb.id AS b, concept_id AS evidence
    FROM
        concepts ca
        JOIN concepts cb USING (concept_id)
        JOIN gui.terms ta ON (ca.label, ca.lang) = (ta.label, ta.lang)
        JOIN gui.terms tb ON (cb.label, cb.lang) = (tb.label, tb.lang)
    WHERE ta.id < tb.id
);
CREATE INDEX aliases_pkey ON gui.aliases(a, b, evidence);
CREATE INDEX aliases_b_idx ON gui.aliases(b);
