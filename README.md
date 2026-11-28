# PRM Egg Updater

Syncs selected files from a Git egg repo into matching server volumes, applies config patches, then optionally restarts containers by UUID.

Profiles live in `data/profiles/*.json`. Active default: `nginx-egg`. Example stub: `cs2-egg.example.json`.

## Requirements

- Volume root reachable from the panel process (`volume_root`, default `/var/lib/pterodactyl/volumes` or `/peto-volumes`)
- `git` and `docker` available to that process
- Single-node layout (panel can write volumes / talk to the Docker socket)

## Install

```bash
blueprint -install prmeggupdater
```

Admin UI: preview → dry-run → apply.

## Profile fields

- `match`: `egg_ids`, `docker_image_contains`, `volume_marker`
- `source`: `type=git`, `repo`, `ref`
- `sync`: `files`, `dirs`
- `patch`: nginx/php hardening helpers
- `restart.mode`: `docker_name_uuid`
