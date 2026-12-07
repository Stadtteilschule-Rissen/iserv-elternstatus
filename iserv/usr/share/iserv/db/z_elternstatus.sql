-- Applied by chkdb. Column grants only: no password hashes, and never the registration code itself.
CREATE USER elternstatus;
GRANT SELECT (id, "user", deleted, firstname, lastname, last_login) ON idm_user TO elternstatus;
GRANT SELECT (id, name) ON idm_role TO elternstatus;
GRANT SELECT (user_id, role_id) ON idm_user_role TO elternstatus;
GRANT SELECT (id, name, owner_id, deleted) ON idm_group TO elternstatus;
GRANT SELECT (user_id, group_id) ON idm_user_group TO elternstatus;
GRANT SELECT (user_id_from, user_id_to, type) ON idm_user_relation TO elternstatus;
GRANT SELECT (user_id, state, expires_at) ON idm_user_registration_code TO elternstatus;
