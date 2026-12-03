-- PostgreSQL definitions only. IDs, table statistics and sequence positions vary between installations.
WITH relations AS (
    SELECT c.* FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
    WHERE n.nspname = 'public'
), definitions AS (
    SELECT relname AS name, jsonb_build_array('relation', relkind, relrowsecurity, relforcerowsecurity)::text AS definition
    FROM relations WHERE relkind IN ('r', 'p', 'v', 'm', 'S', 'f')
    UNION ALL
    SELECT c.relname, jsonb_build_array('column', a.attname, format_type(a.atttypid, a.atttypmod),
        a.attnotnull, a.attidentity, a.attgenerated, pg_get_expr(d.adbin, d.adrelid), co.collname)::text
    FROM relations c JOIN pg_attribute a ON a.attrelid = c.oid
    LEFT JOIN pg_attrdef d ON d.adrelid = c.oid AND d.adnum = a.attnum
    LEFT JOIN pg_collation co ON co.oid = a.attcollation
    WHERE a.attnum > 0 AND NOT a.attisdropped AND c.relkind IN ('r', 'p', 'v', 'm', 'f')
    UNION ALL
    SELECT c.relname, jsonb_build_array('constraint', k.conname, pg_get_constraintdef(k.oid),
        k.convalidated)::text FROM relations c JOIN pg_constraint k ON k.conrelid = c.oid WHERE k.contype <> 'n'
    UNION ALL
    SELECT c.relname, jsonb_build_array('index', pg_get_indexdef(i.indexrelid), i.indisvalid)::text
    FROM relations c JOIN pg_index i ON i.indrelid = c.oid
    UNION ALL
    SELECT c.relname, jsonb_build_array('trigger', pg_get_triggerdef(t.oid), t.tgenabled)::text
    FROM relations c JOIN pg_trigger t ON t.tgrelid = c.oid WHERE NOT t.tgisinternal
    UNION ALL
    SELECT c.relname, jsonb_build_array('sequence', format_type(s.seqtypid, NULL), s.seqstart,
        s.seqincrement, s.seqmin, s.seqmax, s.seqcache, s.seqcycle, r.relname, a.attname)::text
    FROM relations c JOIN pg_sequence s ON s.seqrelid = c.oid
    LEFT JOIN pg_depend dep ON dep.classid = 'pg_class'::regclass AND dep.objid = c.oid AND dep.deptype IN ('a','i')
    LEFT JOIN pg_class r ON r.oid = dep.refobjid LEFT JOIN pg_attribute a ON a.attrelid = r.oid AND a.attnum = dep.refobjsubid
    UNION ALL
    SELECT extname, jsonb_build_array('extension', extname, extversion)::text FROM pg_extension WHERE extname <> 'plpgsql'
)
SELECT name, md5(string_agg(definition, E'\n' ORDER BY definition COLLATE "C")) AS fingerprint
FROM definitions GROUP BY name ORDER BY name COLLATE "C"
