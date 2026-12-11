# Brief — move data/downloads (3.5 GB) to the Hetzner volume

Status: ready · Owner: Sonnet, on the VPS · Written by: celibidache, 2026-12-11

The owner asked for this brief on 2026-12-11. The hub measured the numbers below on that day. Check them again before you act.
This brief covers the move that `2026-11-20-celi-downloads-retention.md` (step 2) proposed. That brief stays open for the retention rule.

## Why

- `/` has 6.0 GB free (84 % used). The hub shows it red: about 2.6 weeks to full.
- `data/downloads` has 16,843 files and 3.7 GB (3.5 GiB). The last 14 days added 378 MB.
- The volume `/mnt/HC_Volume_105444571` has 11 GB free. It is 4–5 times slower for writes. That is acceptable for small attachments.

## Design

Put the files in `/mnt/HC_Volume_105444571/pax/g2-dev/posturi.gov.ro/data/downloads`. Leave a symlink at `data/downloads`.
The project already has three files there with symlinks (2026-11-16). `download_manifest.py` writes its temporary files in the same folder, so its renames stay on one filesystem.

## The trap: the backup skips the folder without an error

`ops/pull-backup.sh` does not follow a symlink:
- `find anunturi downloads -type f` does not enter a symlink. It counts zero files for `downloads`.
- The rsync filter `downloads/***` matches a directory, not a symlink. rsync skips the folder.

Both counts drop by the same number, so the check "fewer files arrived" passes. The next snapshot then has no attachments. Fix the script before the move.

## Do

1. Fix `ops/pull-backup.sh` first. Suggested: `find -H` with both folders, and `rsync -k` (`--copy-dirlinks`). Add a case with a symlinked `downloads` to `webapp/tests/test_pull_backup_sh.py`. The script runs on macOS: check that its rsync supports the option.
2. Ask the owner to push the fix, to pull it on the Mac, and to run `ops/pull-backup.sh` there. The last copy known to the hub is of 2026-12-05 and has 15,812 of these files. Go on only when the snapshot has all files.
3. Look for other readers that do not follow symlinks (`du`, `find`, `tar`, `rsync` without `-L`).
4. Copy while the pipeline can run: `nice rsync -a data/downloads/ <target>/`.
5. Between two runs (the cron starts at 13:15 and 18:33), take the pipeline lock with `flock -n .pipeline.lock` for the whole switch. Stop if a run holds it. Under the lock:
   1. Run the same rsync again.
   2. Check that `rsync -anc --delete --itemize-changes data/downloads/ <target>/` prints nothing.
   3. Rename `data/downloads` to `data/downloads.old`.
   4. Make the symlink.
6. Check `git status`. The `.gitignore` rule must also cover the symlink and `data/downloads.old`.
7. After the next pipeline run, check its log. Most files must be "cached", as before, and new files must be on the volume.

Do not run the pipeline by hand. If a check fails, remove the symlink and rename `data/downloads.old` back, under the same lock. First copy any new file back from the volume.

## Waits for owner

- The push of the fix in step 1.
- The delete of `data/downloads.old`. Nothing is freed before that.

## Done when

- `data/downloads` is a symlink to the volume and one scheduled pipeline run passed with it.
- A run of `ops/pull-backup.sh` after the move has the same number of files in `downloads` as the volume.
- The owner agreed to the delete, and `/` has about 3.5 GB more free space.
