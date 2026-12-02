-- S.P.O.T.-IT - create the first admin account (run LAST, after 01_create_all_databases.sql and 02_seed_rooms_and_lab_items.sql).
--
-- Admins can never sign up through the website (CLAUDE.md section 2), so the
-- first one is inserted by hand.
--
-- BEFORE RUNNING, edit the three values marked  <<< EDIT
--
-- 1) Make a password hash. Open Command Prompt and run (one line):
--      C:\xampp\php\php.exe -r "echo password_hash('YourStrongPassword', PASSWORD_BCRYPT);"
--    Copy the whole output (starts with $2y$...) into the password_hash line below.
--
-- 2) The email MUST end in @dlsud.edu.ph (ALLOWED_DOMAIN), or login refuses it.
--
-- 3) email_verified = 1 is REQUIRED. Login refuses unverified accounts, and this
--    account never receives a confirmation email.
--
-- Note: Profile > Change Password is "Not Yet Supported" in the UI, so pick the
-- password you actually want to keep. To change it later, make a new hash and run:
--   UPDATE spotit_auth_db.users SET password_hash = '<new hash>' WHERE email = '<you>';

USE `spotit_auth_db`;

INSERT INTO `users`
  (`full_name`, `email`, `id_number`, `password_hash`, `role`, `auth_provider`,
   `is_active`, `email_verified`, `email_verified_at`, `created_at`)
VALUES
  ('Your Full Name',                      -- <<< EDIT
   'yourname@dlsud.edu.ph',               -- <<< EDIT
   NULL,
   'PASTE_THE_$2y$_HASH_HERE',            -- <<< EDIT
   'admin', 'manual', 1, 1, NOW(), NOW());
