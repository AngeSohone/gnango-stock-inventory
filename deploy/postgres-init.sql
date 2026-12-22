-- One database and one NON-superuser role per service (superusers bypass row-level security).
-- Local development only: passwords equal the role names.
CREATE ROLE account LOGIN NOSUPERUSER NOBYPASSRLS PASSWORD 'account';
CREATE DATABASE account OWNER account;
CREATE ROLE inventory LOGIN NOSUPERUSER NOBYPASSRLS PASSWORD 'inventory';
CREATE DATABASE inventory OWNER inventory;
CREATE ROLE marketing LOGIN NOSUPERUSER NOBYPASSRLS PASSWORD 'marketing';
CREATE DATABASE marketing OWNER marketing;
CREATE ROLE sales LOGIN NOSUPERUSER NOBYPASSRLS PASSWORD 'sales';
CREATE DATABASE sales OWNER sales;
CREATE ROLE catalog LOGIN NOSUPERUSER NOBYPASSRLS PASSWORD 'catalog';
CREATE DATABASE catalog OWNER catalog;
-- Integration tests create their own databases with this role.
CREATE ROLE tester LOGIN NOSUPERUSER NOBYPASSRLS CREATEDB PASSWORD 'tester';

-- Shared by every service's worker: events travel through broker_* tables of this database.
-- Holds nothing else; its password is separate from the business databases'.
CREATE ROLE events LOGIN NOSUPERUSER NOBYPASSRLS PASSWORD 'events';
CREATE DATABASE events OWNER events;
