#!/bin/bash
# Applies the CRM's database changes that this database does not have yet, each in one transaction with its own record.
set -euo pipefail

psql -qv ON_ERROR_STOP=1 -c 'CREATE SCHEMA IF NOT EXISTS crm_setup; CREATE TABLE IF NOT EXISTS crm_setup.migrations (name text PRIMARY KEY, applied_at timestamptz NOT NULL DEFAULT now())' 2>/dev/null

for file in /migrations/*.sql; do
    name=$(basename "$file" .sql)
    if [ -n "$(psql -Atc "SELECT 1 FROM crm_setup.migrations WHERE name = '$name'")" ]; then
        continue
    fi
    echo "Applying $name"
    PGOPTIONS='-c client_min_messages=warning' psql -qv ON_ERROR_STOP=1 -1 -o /dev/null -f "$file" -c "INSERT INTO crm_setup.migrations (name) VALUES ('$name')"
done

psql -qc "NOTIFY pgrst, 'reload schema'"
