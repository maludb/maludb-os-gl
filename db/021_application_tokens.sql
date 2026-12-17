-- 021: APPLICATION TOKENS and EXTERNAL REFERENCES (the owner's decision D15, 2026-12-17; docs/gl-application-api.md).
--
-- Another application of the suite (the Cidery first) writes the books through the token API: vendors and customers
-- are made in the ledger as that application makes them, and each of its documents sends its journal entry, bill or
-- invoice. This amends D7 ("nothing automated writes the books but a hired agent through the kernel") for exactly one
-- door: an application token, minted by the GL admin, long-lived until revoked, carrying only the rights it was given.
--
--   · the raw form is `glapp_` + 48 hex characters, shown once; only its sha256 is stored;
--   · `rights` is a subset of gl_rights — the token can do no more than these, and no more than `member_id` may
--     (the accountable person: every row the application writes is written as that member, and gl_has_right() still
--     answers for them, so withdrawing the person's role shuts the token);
--   · `drafts_only`: the application drafts and a person posts, approves and issues (the D7 posture, per token);
--   · external_refs is how an application names its own record ("supplier:12", "receipt:340"): one ledger record per
--     (application, kind, reference), so a call repeated after a timeout makes nothing twice.
BEGIN;

CREATE TABLE application_tokens (
    id               bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    application_key  text NOT NULL CHECK (application_key ~ '^[a-z][a-z0-9_]{1,39}$'),   -- the suite's catalog key: cidery, hr, reservations…
    label            text NOT NULL,
    token_hash       text NOT NULL UNIQUE,                     -- sha256(raw)
    token_hint       text NOT NULL,                            -- the last four characters, to tell two tokens apart
    member_id        bigint NOT NULL REFERENCES members(id) ON DELETE RESTRICT,          -- the accountable person; the writes are theirs
    rights           text[] NOT NULL DEFAULT '{}',
    drafts_only      boolean NOT NULL DEFAULT false,
    last_used_at     timestamptz,
    last_used_ip     inet,
    use_count        bigint NOT NULL DEFAULT 0,
    expires_at       timestamptz,                              -- NULL = until revoked
    revoked_at       timestamptz,
    revoked_by       bigint REFERENCES members(id) ON DELETE SET NULL,
    created_by       bigint REFERENCES members(id) ON DELETE SET NULL,
    created_at       timestamptz NOT NULL DEFAULT now(),
    updated_at       timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX application_tokens_app_idx ON application_tokens (application_key);
CREATE INDEX application_tokens_member_idx ON application_tokens (member_id);
CREATE INDEX application_tokens_revoked_by_idx ON application_tokens (revoked_by);
CREATE INDEX application_tokens_created_by_idx ON application_tokens (created_by);
CREATE TRIGGER application_tokens_touch BEFORE UPDATE ON application_tokens FOR EACH ROW EXECUTE FUNCTION touch_updated_at();

-- A right the catalogue does not know is refused at the door, not discovered later.
CREATE OR REPLACE FUNCTION gl_application_token_guard() RETURNS trigger
    LANGUAGE plpgsql AS $$
DECLARE bad text;
BEGIN
    SELECT r INTO bad FROM unnest(NEW.rights) r WHERE NOT EXISTS (SELECT 1 FROM gl_rights g WHERE g.right_key = r) LIMIT 1;
    IF bad IS NOT NULL THEN
        RAISE EXCEPTION 'There is no right called %', bad;
    END IF;
    IF 'settings.manage' = ANY (NEW.rights) OR 'periods.manage' = ANY (NEW.rights) OR 'journal.override' = ANY (NEW.rights) OR 'bank.reconcile' = ANY (NEW.rights) THEN
        RAISE EXCEPTION 'An application token never runs the ledger: settings, periods, overrides and reconciliations stay with people';
    END IF;
    IF TG_OP = 'UPDATE' AND (NEW.token_hash <> OLD.token_hash OR NEW.application_key <> OLD.application_key OR NEW.member_id <> OLD.member_id) THEN
        RAISE EXCEPTION 'A token''s value, application and accountable person never change; revoke it and mint another';
    END IF;
    IF TG_OP = 'UPDATE' AND OLD.revoked_at IS NOT NULL AND NEW.revoked_at IS NULL THEN
        RAISE EXCEPTION 'A revoked token stays revoked';
    END IF;
    RETURN NEW;
END$$;
CREATE TRIGGER application_tokens_guard BEFORE INSERT OR UPDATE ON application_tokens FOR EACH ROW EXECUTE FUNCTION gl_application_token_guard();

-- Resolve a presented token: the live row, stamped as used. One call per request.
CREATE OR REPLACE FUNCTION gl_application_token_use(p_hash text, p_ip inet DEFAULT NULL)
    RETURNS TABLE (token_id bigint, application_key text, label text, member_id bigint, rights text[], drafts_only boolean)
    LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
BEGIN
    RETURN QUERY
        UPDATE application_tokens t
           SET last_used_at = now(), last_used_ip = COALESCE(p_ip, t.last_used_ip), use_count = t.use_count + 1
          FROM members m
         WHERE t.token_hash = p_hash AND t.revoked_at IS NULL AND (t.expires_at IS NULL OR t.expires_at > now())
           AND m.id = t.member_id AND m.status = 'active' AND m.capability IS NOT NULL
        RETURNING t.id, t.application_key, t.label, t.member_id, t.rights, t.drafts_only;
END$$;
REVOKE ALL ON FUNCTION gl_application_token_use(text, inet) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION gl_application_token_use(text, inet) TO gl_rw;

CREATE TABLE external_refs (
    application_key  text NOT NULL CHECK (application_key ~ '^[a-z][a-z0-9_]{1,39}$'),
    record_type      text NOT NULL CHECK (record_type IN ('vendor', 'customer', 'journal_entry', 'bill', 'invoice')),
    external_ref     text NOT NULL CHECK (external_ref ~ '^[A-Za-z0-9][A-Za-z0-9._:/#-]{0,119}$'),
    record_id        bigint NOT NULL,
    token_id         bigint REFERENCES application_tokens(id) ON DELETE SET NULL,
    created_at       timestamptz NOT NULL DEFAULT now(),
    updated_at       timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (application_key, record_type, external_ref)
);
CREATE INDEX external_refs_record_idx ON external_refs (record_type, record_id);
CREATE INDEX external_refs_token_idx ON external_refs (token_id);
CREATE TRIGGER external_refs_touch BEFORE UPDATE ON external_refs FOR EACH ROW EXECUTE FUNCTION touch_updated_at();

GRANT SELECT, INSERT, UPDATE ON application_tokens TO gl_rw;
GRANT SELECT, INSERT, UPDATE, DELETE ON external_refs TO gl_rw;

COMMIT;
