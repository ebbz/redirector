# Time-based redirector

A small PHP and MySQL application that redirects requests to `/` according to
the latest scheduled start time. Each rule stays active until a later rule
starts. Before the first rule, visitors see a fallback page. Other paths return
404.

All schedule times are entered in the `Europe/Amsterdam` timezone and stored in
UTC. Nonexistent or ambiguous local times during daylight-saving transitions
are rejected. Redirects use HTTP `302` and are not cached.

## Requirements

- PHP 8.1+ with PDO and PDO MySQL enabled
- MySQL 8.0+ (or a compatible MySQL server)
- Apache with `mod_rewrite`, or another web server configured to serve the
  `public` directory as the document root

## Setup

1. Create a MySQL database and user, then apply `database/schema.sql`.
2. Copy `config.example.php` to `config.php` in the repository root. Set the
   database DSN, username, and password in that file. Set the admin username
   and a PHP password hash; do not put the plaintext password in the config.
   Generate the hash with:

   ```sh
   php -r "echo password_hash('replace-with-a-strong-password', PASSWORD_DEFAULT), PHP_EOL;"
   ```

3. Configure the web server document root to the repository's `public`
   directory. With Apache, `public/.htaccess` routes non-file requests through
   the front controller.
4. Visit `/admin.php` and sign in to add redirect rules.

For local development, run `php -S 127.0.0.1:8000 -t public`. The local
`config.php` is ignored by Git so database credentials and the admin password
hash are not committed.

## Rule behavior

- Rules have a unique start time and an absolute `http://` or `https://`
  destination URL.
- The active rule is the rule with the latest start time at or before the
  current instant. Rules have no enable/disable toggle; deleting a rule removes
  it from the schedule.
- A new rule becomes active at its start time and remains active until the next
  rule starts. Deleting a future rule leaves the prior rule active.
- Before any rule starts, the root path displays the fallback page.
- Only the exact root path `/` is eligible. Query strings do not affect matching.
