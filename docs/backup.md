# Backup and restore

`ada:backup:create` writes one archive of everything Ada keeps: the database and the files of the media directory
(uploads, generated images, sounds and videos). `ada:backup:restore` puts it back on a new installation, and the image
carries what both need (the PostgreSQL client), so there is nothing to install.

## What is in the archive, and what is not

In it: every account, conversation, memory, scheduled task and file, the configuration of the instance (providers,
models, tiers and the rest of Administration), and the secrets stored in the database (provider keys, calendar and feed
addresses, connector tokens), still encrypted by the key of the instance.

**Not in it, keep it apart**: `.env`. A backup holds the secrets *encrypted*: without the
`ADA_ENCRYPTION_KEY` of `.env` (or the `APP_SECRET` it derives from) a restoration is refused, because everything
encrypted, the configuration of the instance included, would be unreadable. Copy `.env` whenever you change it, and
not to the same place as the archives.

Not in it either, by design: sessions, "remember me" tokens, password-reset links, the queue of messages and the locks.
After a restoration everyone signs in again, and a message that was waiting for an answer is sent again by its author.

The archive holds every conversation: set a passphrase (below) as soon as it leaves the host.

## Create

```bash
docker compose exec php php bin/console ada:backup:create
docker compose exec php php bin/console ada:backup:list
```

The archive is `ada-backup-<date>Z-<version>.tar` in the backup directory (`/srv/app/backups`, the `backups` volume of
`compose.yaml`; `ADA_BACKUP_DIR` changes it). It is written under a temporary name and only takes its final name once
complete. Its mode is `0600`. The peak of disk space is the archive plus a dump of the database.

A copy on the disk it protects protects nothing: **bind the volume to a directory of the host that you copy
elsewhere**, with an override such as

```yaml
# compose.override.yaml
volumes:
    backups:
        driver: local
        driver_opts: { type: none, o: bind, device: /srv/ada-backups }
```

### Encrypt the archive

Set `ADA_BACKUP_PASSPHRASE` in `.env` (a long random passphrase) and the archives are encrypted as they are written
(`.tar.enc`). It is not the key of the secrets: losing one must not lose both, and the passphrase is needed to restore
or verify an encrypted archive. Without it, `ada:backup:create` reminds you that the archive is in clear.

Once the passphrase is set, an archive in clear is refused by `ada:backup:verify` and `ada:backup:restore`: it could be
a file somebody put there. One you made before setting the passphrase is accepted with `--allow-unencrypted`.

### Every night

In Administration → **Advanced**, under Backup, set the schedule (`0 2 * * *`) and how many archives are kept. These
are `advanced.backup.schedule` and `advanced.backup.keep` of the [configuration](configuration/instance.md#advanced).

`schedule` is a cron expression in server time; without it nothing is backed up automatically (a volume that is not
bound to the host would fill the disk it protects). After each successful backup only the `keep` newest archives are
kept (7 by default, `--keep=` on the command line does the same by hand); a failed one deletes nothing. The backup
runs in `worker-scheduler`, like the memory maintenance: 02:00 leaves it room before the one at 03:00. A failure is
an `error` line in the logs (and Sentry, if you use it), and `ada:status` shows the date of the last run and of the last failure of `RunBackup`.

## Verify

```bash
docker compose exec php php bin/console ada:backup:verify ada-backup-20261221-020000Z-0.6.0.tar
```

It reads the whole archive and checks its format, its digests, that its encryption key is the one of this instance and
that its version is the one of the code, and writes nothing. Do it from time to time: a backup nobody restored is only a
hope. Files that were deleted while the backup ran are reported, and stay missing after a restoration.

## Restore on a new server

1. Install Ada **at the version of the archive** (the version is in its name; `ADA_VERSION` in `.env`) with the
   `.env` you saved. Do not start it yet.
2. Start the database alone: `docker compose up -d --wait database`.
3. Run the restoration with the archive mounted, from the directory of `compose.yaml`. The container user reads it:
   give it the file rather than opening it to everyone on the host, it holds every conversation.

   ```bash
   sudo chown "$(docker compose run --rm --no-deps php id -u)" ada-backup-20261221-020000Z-0.6.0.tar
   chmod 600 ada-backup-20261221-020000Z-0.6.0.tar
   docker compose run --rm --no-deps -v "$PWD/ada-backup-20261221-020000Z-0.6.0.tar:/restore/archive.tar:ro" \
       php php bin/console ada:backup:restore /restore/archive.tar
   ```

4. `docker compose up -d`.

The restoration checks everything before it writes anything. It refuses, and says why, when:

- the encryption key is not the one of the backup (use the `.env` of the instance that was backed up);
- the archive comes from another version of the schema: restore with the version of the archive, then
  [update](updating.md) as usual (this is the way to go to a newer release);
- the instance already holds data (an account, a file): add `--force` to replace it on purpose, and it asks you to confirm;
- other connections are open on the database: stop the rest of Ada first (`docker compose stop php worker-chat
  worker-scheduler worker-channels`);
- the archive is truncated, altered, or holds anything Ada does not write: its manifest is signed with the encryption
  key of the instance, so an archive in clear that somebody rewrote, digests included, is refused too.

A scheduled task whose time passed while Ada was down runs once at the next start. Files of the media directory that are
not in the archive are left as they are.

A restoration brings back the accounts as they were: a terminal unlinked, a password changed or an account blocked
after the backup was made are undone. Check them once Ada is up.

A backup made before an account was deleted still holds its data until you delete the archive: there is no automatic
expiry beyond `keep`.

## Without the commands

For a database outside the compose stack, the old way still works: `pg_dump` the database and archive the media directory
by hand, and restore with `psql` and `tar`. You then also have to keep the sessions out and know that a dump of a version
only restores on the same or a newer one.
