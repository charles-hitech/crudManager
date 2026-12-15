# Server environment (secrets): how the key decrypts, setup, editing, rotation, incidents

PRIVATE. This folder is in Git for the team and is excluded from the deploy upload
(`--exclude='./docs-private'` in `.github/workflows/deploy-staging.yml`), so it never reaches the server.
Do not copy its content into README.md, `.env.example` or any file that is deployed
(`tests/Unit/DeployExcludesPrivateDocsTest.php` fails when the details leak into them).

## 1. How the key decrypts the env

```
Git                         Server
.env.staging.encrypted ──deploy──▶ releases/<id>/.env.encrypted   (same bytes, unreadable without the key)
GitHub secret APP_ENV_SEED ─deploy─▶ a key file on the server, outside the app folder   (1 line "base64:...")

every request, before Laravel boots (bootstrap/app.php → app/Support/EncryptedEnv.php):
  1. a plain .env exists?  yes → use it, stop (local development / migration safety)
  2. no .env.encrypted?    → stop
  3. find the key: an environment variable, else the key file kept outside the app folder
                   (exact names and paths: password manager note "Staging env key location")
  4. decrypt .env.encrypted in memory:  Illuminate Encrypter, AES-256-CBC, random IV per file,
     HMAC-SHA-256 tag (a wrong key or a changed byte fails), payload is serialized
     (the exact call `php artisan env:decrypt` makes)
  5. parse KEY=VALUE lines and put them into the PHP process environment (getenv / $_ENV / $_SERVER);
     variables the server already has win, like with a normal .env
  6. Laravel boots and reads env() / config() as usual
```
The plain text exists only in the memory of the running PHP process. Nothing is written to disk, and the deploy skips
`php artisan config:cache` when there is no plain `.env`, because the config cache would write every secret to
`bootstrap/cache/config.php`.

The "key" is a 32-byte random value printed as `base64:...` by `php artisan env:encrypt` (51 characters). It is not
`APP_KEY`: `APP_KEY` encrypts database columns, this key only opens the env file. Never use the same value for both.

If the key is missing or wrong the site answers "Server configuration error" and the reason goes to the server error log
(`EncryptedEnv: no decryption secret found` / `EncryptedEnv: could not decrypt .env.encrypted`).

## 2. Names and locations

| What | Where |
|---|---|
| Encrypted env in Git | `.env.staging.encrypted` (deploy installs it as `.env.encrypted` in the release) |
| Key in GitHub | repository secret `APP_ENV_SEED` (old name `LARAVEL_ENV_ENCRYPTION_KEY` still works) |
| Key on the server | a file in the account's home, outside the app folder, folder mode 700, file mode 400. **Exact path: password manager note "Staging env key location"** (kept out of this repo on purpose) |
| Key backup | the team password manager (never in Git, never next to database backups) |

`<deploy folder>` is the folder name of `DEPLOY_PATH` (for example `staging_app`), so staging and production in one
account never share a key. The deploy writes the key file from the GitHub secret over SSH (stdin, never on a command
line) and first proves that the secret opens the committed file, so a wrong secret stops the deploy before the server
is touched.

## 3. Older key locations and moving the key

Earlier versions kept the key in other places; the loader still reads them as fallbacks and the deploy removes them after
the switch to the new release (the release still live reads them until then). The old and new paths and the one-time
move commands are in the password manager note "Staging env key location" (not written here on purpose: this file is
in Git, and a path next to the code is a map to the key for anyone who reads the repo).

## 4. First setup

Needs a plain `.env.staging` with the staging values (never committed; it is git-ignored).

```bash
php artisan env:encrypt --env=staging        # prints the key ONCE: save it in the password manager
rm .env.staging
```
Put the printed `base64:...` key into the GitHub secret `APP_ENV_SEED` (whole value, no spaces or quotes), commit
`.env.staging.encrypted`, push. After the deploy works, delete the old plain `DEPLOY_PATH/.env` on the server and deploy again.

Always give `--key` to `env:encrypt` later; without it a NEW key is generated and the deploy fails until the GitHub
secret is updated.

## 5. Changing a value (add / change / remove)

**Normal way: edit locally, then deploy.** The key comes from the password manager (the key printed by `env:encrypt`;
it is the value of the GitHub secret `APP_ENV_SEED`, NOT `APP_KEY`).

```bash
php artisan env:edit --key="base64:..."      # local: edits .env.staging.encrypted
git add .env.staging.encrypted && git commit && git push      # deploy puts it on the server
```
`env:edit` decrypts into a private temp file, opens `$EDITOR` (nano / notepad; VS Code: `--editor="code --wait"`),
checks the syntax, lists the changed variable NAMES only (never values), re-encrypts with the SAME key, wipes the temp file.
It refuses to change `APP_KEY` unless `--allow-app-key-change` (encrypted database columns would become unreadable;
move the old key to `APP_PREVIOUS_KEYS` instead).

**Emergency only: on the server.** In `~/staging_app/current` run `php artisan env:edit`. On the installed copy
(`.env.encrypted`) the command does NOT read the stored key: it asks for the key (hidden prompt; paste it from the
password manager) or takes `--key`. Without a terminal and without `--key` it stops. It then restarts the queue.
Make the SAME change in Git (edit locally as above) or the next deploy overwrites the server copy.
This extra step stops accidental and scripted edits; someone with a shell on the account can still read the key file and
type it, so it is not a defence against a server takeover.

Manual fallback: `php artisan env:decrypt --env=staging --key=... --force`, edit `.env.staging`,
`php artisan env:encrypt --env=staging --key=... --force`, `rm .env.staging`.
## 6. Rotating the key

```bash
php artisan env:decrypt --env=staging --key="OLD" --force      # .env.staging
php artisan key:generate --show                                 # prints NEW (changes nothing)
php artisan env:encrypt --env=staging --key="NEW" --force
rm .env.staging
```
Update the GitHub secret `APP_ENV_SEED` to NEW, commit and push `.env.staging.encrypted`; the deploy writes NEW to the
server. Update the password manager.

## 7. Incident: key or cPanel login leaked

Treat every value as leaked (the attacker may already have read them).

1. Lock the door: change the cPanel password, reset 2FA, remove unknown SSH keys (cPanel > SSH Access), log out sessions.
2. Rotate the values themselves, then the key (section 6): DB password, Shopify / Erply tokens, mail password,
   `CRON_ACCESS_KEY`, the GitHub deploy key (`SSH_PRIVATE_KEY`), and `APP_KEY` (put the old one in
   `APP_PREVIOUS_KEYS` so encrypted columns still open).
3. Look for backdoors: new PHP files, `eval` / `base64_decode` in uploads, unknown cron jobs, `.htaccess` changes, new
   database admins. When in doubt deploy a clean release from Git and clear `storage/` of anything unknown.
4. Keep the logs, tell the host, and check whether personal data was exposed (privacy / breach-notification duties).

## 8. Deploy errors seen so far

| Message | Meaning | Fix |
|---|---|---|
| Setup SSH fails | A repository secret (`SSH_PRIVATE_KEY`, `SSH_HOST`, `SSH_USER`, `SSH_PORT`) is empty or the key is not a valid private key | The step names the empty secret; re-enter it |
| "Could not decrypt .env.staging.encrypted with APP_ENV_SEED" | The secret is not the key this file was encrypted with (usually `env:encrypt` was run again without `--key`) | Test locally: `php artisan env:decrypt --env=staging --key="base64:..." --filename=.env.verify --force` (delete `.env.verify` after). Put the working key in the secret, or re-encrypt with the secret's key (`--key=... --force`) |
| Browser: "Server configuration error" | Key missing or wrong on the server | Server error log (section 1); check the key file and its permissions (password manager note "Staging env key location") |
| `env:encrypt` says "Environment file not found" | `.env.staging` does not exist locally | Recreate it (decrypt first, or copy the server values) |

## 9. Limits (be honest about them)

- The key has to be on the server for the app to start. Anyone who can log in to the cPanel account, or run code as it,
  can read it and decrypt the env. 2FA on cPanel, an IP allow-list, key-only SSH and a short login list matter more
  than the file name.
- This setup protects against leaks of Git, backups, uploads and web downloads of the env file, not against a server
  takeover.
- Real removal of the key from the server needs a VPS or cloud host with an instance identity (AWS IAM role + Secrets
  Manager, Google Cloud service account on the VM) or a secret-manager service whose token is revocable and IP-locked
  (for example Doppler). That is a possible later step, not part of this setup.
