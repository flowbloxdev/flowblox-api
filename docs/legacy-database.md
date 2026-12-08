# Existing databases

Fresh installs have no product, ecommerce, license-token or key-store tables. Existing databases
are not destructively altered on startup. If your previous schema contains `FbLicenseToken`,
`FbUserProducts`, `FbProducts` or `FbKeyStore`, back up it and decide whether their contents must be
retained for historical/legal reasons before migrating. Existing foreign keys from these tables
can otherwise block account deletion. On the chosen backup-tested database, remove the retired
tables in dependency order: `FbLicenseToken`, `FbUserProducts`, `FbProducts`, `FbKeyStore`.
No automatic DROP migration is provided. Ordinary project, extension, account and session tables
must be retained. Remove the old deployed `api/commercial/` directory too.
