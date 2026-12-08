# Quick start: your own FlowBlox Project Space and Extension API

FlowBlox is open source. Feel free to host your own shared projects and extensions in your
company or home network, connect your clients, and extend the service to fit your needs.

1. Get the deployment ZIP from [Releases](https://github.com/flowbloxdev/flowblox-api/releases).
   Before the first published release, clone this repository. You need Apache/PHP and MySQL or
   MariaDB; see the [README requirements](README.md#requirements). No compilation or Composer
   installation on the server is needed.
2. Upload the complete `api/` directory, including hidden `.htaccess` files and `_private/`,
   to your site's `/api/` directory. Do not upload `.git`, tests, scripts or local runtime state.
3. Copy `api/config/db_config.example.php` to `api/config/db_config.php` and set your database
   host, port, user, password and database name. Use an empty database for a fresh installation.
   The first request initializes the schema and migrations; the DB user needs the relevant rights.
4. Copy `services_config.example.php` to `services_config.php` in the same folder. Set
   `public_api_base_url` (e.g. `https://your-server/api`), SMTP host/port/TLS, user/password/sender,
   and `virustotal_api_key` for scanned uploads. SMTP is needed for confirmation and password reset.
   Uploads are sent to VirusTotal; do not treat this configuration as fully offline storage.
5. Give PHP write access to private rate-limit and log directories. Keep configs and `_private/`
   HTTP-inaccessible. Call `/api/apimetadata.php`; then register and confirm a test account.
6. In FlowBlox options, set `Api.ProjectServiceBaseUrl` and `Api.ExtensionServiceBaseUrl` to
   your API base URL. Use your server's LAN/DNS address, not `localhost` on another device.
   Your self-hosted instance has its own accounts and catalog. You are ready to share flows!

Optional: generate an admin key with `php api/tools/configure_admin_key.php`. No special admin
account is needed. There is no admin dashboard yet - contributions are welcome, and you are
very welcome to extend it! Administration can also stay disabled by leaving its config empty.

For FileZilla, upload only the `api/` contents into the remote API directory. Preserve the real
server configs, logs and limiter state on updates. Remove old `commercial/` endpoints when
replacing a legacy instance. Read [README.md](README.md) for environment overrides, retention,
upload timeouts, existing database upgrades and the local XAMPP Alias setup.
