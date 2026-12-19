-- Runs once, when the Postgres volume is created.
-- Evolution API keeps its own database: sharing "condominus" meant every
-- `php artisan migrate:fresh` dropped Evolution's tables too.
CREATE DATABASE evolution;
-- Database for the test suite (phpunit.xml forces DB_DATABASE=condominus_test).
CREATE DATABASE condominus_test;
