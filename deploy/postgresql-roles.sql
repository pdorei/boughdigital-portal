-- The database and its two logins. Run once as the administrator:
--   sudo -u postgres psql -v db=boughdigital -v owner=boughdigital -v app=boughdigital_app -f postgresql-roles.sql
-- Then set two different passwords. psql asks for them, so they are not kept in a history or a log:
--   sudo -u postgres psql -c '\password boughdigital'
--   sudo -u postgres psql -c '\password boughdigital_app'
-- Staging gets its own names, for example portal_staging, portal_staging and portal_staging_app.
\set ON_ERROR_STOP on

-- Owns the tables. Only for migrations and backups.
create role :"owner" login nosuperuser nobypassrls nocreatedb nocreaterole;
-- The portal. It owns nothing, so the rules of docs/postgresql-rls.md apply to it.
create role :"app" login nosuperuser nobypassrls nocreatedb nocreaterole;

create database :"db" owner :"owner" encoding 'UTF8' template template0;
revoke all on database :"db" from public;
grant connect on database :"db" to :"app";

-- A forgotten transaction or a runaway question may not block everybody else.
alter role :"app" in database :"db" set statement_timeout = '120s';
alter role :"app" in database :"db" set idle_in_transaction_session_timeout = '5min';
