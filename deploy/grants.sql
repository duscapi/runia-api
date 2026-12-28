-- Execute as postgres inside runia_control; both roles must exist.
REVOKE ALL ON DATABASE runia_control FROM PUBLIC;
GRANT CONNECT ON DATABASE runia_control TO runia_app;
REVOKE CREATE ON SCHEMA public FROM PUBLIC;
GRANT USAGE ON SCHEMA public,core,catalog,licensing,billing,distribution,security TO runia_app;
GRANT SELECT,INSERT,UPDATE,DELETE ON ALL TABLES IN SCHEMA public,core,catalog,licensing,billing,distribution,security TO runia_app;
GRANT USAGE,SELECT ON ALL SEQUENCES IN SCHEMA public,core,catalog,licensing,billing,distribution,security TO runia_app;
ALTER DEFAULT PRIVILEGES FOR ROLE runia_migrate GRANT SELECT,INSERT,UPDATE,DELETE ON TABLES TO runia_app;
ALTER DEFAULT PRIVILEGES FOR ROLE runia_migrate GRANT USAGE,SELECT ON SEQUENCES TO runia_app;
-- Audit rows and published plan versions cannot be modified by the runtime role.
REVOKE UPDATE,DELETE,TRUNCATE ON security.audit_logs,catalog.plan_versions FROM runia_app;
REVOKE INSERT,UPDATE,DELETE ON public.migrations FROM runia_app;
