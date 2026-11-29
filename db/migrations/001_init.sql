CREATE EXTENSION IF NOT EXISTS vector;

-- A tenant is one brokerage company.
CREATE TABLE tenants (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  name text NOT NULL UNIQUE,
  agent_name text NOT NULL DEFAULT 'Sara',
  wa_phone_number_id text UNIQUE,
  timezone text NOT NULL DEFAULT 'Africa/Cairo',
  handoff_phone text,
  handoff_value_egp numeric(14,0) NOT NULL DEFAULT 15000000,
  brand_voice jsonb NOT NULL DEFAULT '{}'::jsonb,
  created_at timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE developers (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
  name text NOT NULL,
  description text,
  website text,
  created_at timestamptz NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, name)
);

CREATE TABLE projects (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
  developer_id uuid NOT NULL REFERENCES developers(id) ON DELETE CASCADE,
  name text NOT NULL,
  area text,
  city text,
  delivery_date date,
  description text,
  created_at timestamptz NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, developer_id, name)
);

CREATE TABLE units (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
  project_id uuid NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
  unit_code text NOT NULL,
  type text,
  bedrooms int,
  bua_m2 numeric(8,2),
  floor int,
  finishing text,
  list_price_egp numeric(14,0) CHECK (list_price_egp IS NULL OR list_price_egp > 0),
  status text NOT NULL DEFAULT 'available' CHECK (status IN ('available','reserved','sold')),
  price_as_of timestamptz NOT NULL DEFAULT now(),
  created_at timestamptz NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, project_id, unit_code)
);
CREATE INDEX units_search ON units (tenant_id, status, bedrooms, list_price_egp);

CREATE TABLE payment_plans (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
  project_id uuid NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
  name text NOT NULL,
  down_payment_pct numeric(5,2) CHECK (down_payment_pct BETWEEN 0 AND 100),
  years int CHECK (years BETWEEN 0 AND 20),
  installment_freq text NOT NULL DEFAULT 'quarterly' CHECK (installment_freq IN ('monthly','quarterly','semiannual','yearly')),
  maintenance_pct numeric(5,2),
  valid_from date,
  valid_to date,
  notes text,
  created_at timestamptz NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, project_id, name)
);

CREATE TABLE documents (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
  project_id uuid REFERENCES projects(id) ON DELETE SET NULL,
  kind text NOT NULL DEFAULT 'faq' CHECK (kind IN ('brochure','faq','policy','notes')),
  title text NOT NULL,
  sha256 text NOT NULL,
  status text NOT NULL DEFAULT 'ingested',
  ingested_at timestamptz NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, sha256)
);

-- Descriptive text only. Prices and availability stay in SQL tables.
CREATE TABLE chunks (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
  document_id uuid NOT NULL REFERENCES documents(id) ON DELETE CASCADE,
  project_id uuid REFERENCES projects(id) ON DELETE SET NULL,
  ord int NOT NULL,
  text text NOT NULL,
  embedding vector(1536) NOT NULL
);
CREATE INDEX chunks_tenant ON chunks (tenant_id, project_id);
CREATE INDEX chunks_embedding ON chunks USING hnsw (embedding vector_cosine_ops);

CREATE TABLE leads (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
  name text,
  phone_e164 text NOT NULL,
  source text NOT NULL DEFAULT 'manual' CHECK (source IN ('meta_ad','portal','web','csv','referral','whatsapp_inbound','manual')),
  source_ref text,
  stage text NOT NULL DEFAULT 'new' CHECK (stage IN ('new','contacted','engaged','qualified','visit_booked','handed_off','dormant','opted_out')),
  score int NOT NULL DEFAULT 0 CHECK (score BETWEEN 0 AND 100),
  budget_egp_min numeric(14,0),
  budget_egp_max numeric(14,0),
  payment_mode text CHECK (payment_mode IS NULL OR payment_mode IN ('cash','installments')),
  down_payment_egp numeric(14,0),
  areas text[] NOT NULL DEFAULT '{}',
  unit_type text,
  purpose text CHECK (purpose IS NULL OR purpose IN ('live','invest')),
  timeline text,
  human_owned boolean NOT NULL DEFAULT false,
  notes text,
  first_seen timestamptz NOT NULL DEFAULT now(),
  last_inbound_at timestamptz,
  followups_sent int NOT NULL DEFAULT 0,
  UNIQUE (tenant_id, phone_e164)
);

CREATE TABLE consents (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
  lead_id uuid NOT NULL REFERENCES leads(id) ON DELETE CASCADE,
  channel text NOT NULL CHECK (channel IN ('whatsapp','voice','recording')),
  basis text NOT NULL,
  evidence_ref text,
  given_at timestamptz NOT NULL DEFAULT now(),
  withdrawn_at timestamptz
);

CREATE TABLE messages (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
  lead_id uuid NOT NULL REFERENCES leads(id) ON DELETE CASCADE,
  direction text NOT NULL CHECK (direction IN ('in','out')),
  wa_message_id text,
  body text NOT NULL,
  template_name text,
  tool_calls jsonb,
  created_at timestamptz NOT NULL DEFAULT now()
);
CREATE UNIQUE INDEX messages_wa_unique ON messages (tenant_id, wa_message_id) WHERE wa_message_id IS NOT NULL;
CREATE INDEX messages_lead ON messages (lead_id, created_at);

CREATE TABLE visits (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
  lead_id uuid NOT NULL REFERENCES leads(id) ON DELETE CASCADE,
  slot text NOT NULL,
  created_at timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE handoffs (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
  lead_id uuid NOT NULL REFERENCES leads(id) ON DELETE CASCADE,
  reason text NOT NULL,
  summary text NOT NULL,
  created_at timestamptz NOT NULL DEFAULT now(),
  accepted_at timestamptz
);

CREATE TABLE events (
  id bigserial PRIMARY KEY,
  tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
  lead_id uuid,
  type text NOT NULL,
  payload jsonb NOT NULL DEFAULT '{}'::jsonb,
  created_at timestamptz NOT NULL DEFAULT now()
);

-- Row-level security: a session sees only the tenant in app.tenant_id.
-- The admin console sets app.bypass = 'on' to manage every brokerage.
DO $$
DECLARE t text;
BEGIN
  FOREACH t IN ARRAY ARRAY['developers','projects','units','payment_plans','documents','chunks','leads','consents','messages','visits','handoffs','events']
  LOOP
    EXECUTE format('ALTER TABLE %I ENABLE ROW LEVEL SECURITY', t);
    EXECUTE format('ALTER TABLE %I FORCE ROW LEVEL SECURITY', t);
    EXECUTE format($p$CREATE POLICY tenant_isolation ON %I USING (
        current_setting('app.bypass', true) = 'on'
        OR tenant_id = nullif(current_setting('app.tenant_id', true), '')::uuid)
      WITH CHECK (
        current_setting('app.bypass', true) = 'on'
        OR tenant_id = nullif(current_setting('app.tenant_id', true), '')::uuid)$p$, t);
  END LOOP;
END $$;
