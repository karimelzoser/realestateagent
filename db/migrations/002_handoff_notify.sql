ALTER TABLE handoffs ADD COLUMN notified_at timestamptz;
ALTER TABLE leads ADD COLUMN last_outbound_at timestamptz;
