# PRM Egg Updater

Egg profillerine göre sunucu volume’larını GitHub’dan senkronlar ve (opsiyonel) Docker container’ları restart eder.

## MVP

- Profil registry: `data/profiles/*.json`
- İlk aktif profil: **nginx-egg** (privacy / error pages / harden)
- CS2 için örnek: `cs2-egg.example.json` (disabled)

## Gereksinim

Panel process’inin şunlara erişmesi gerekir:

- `/var/lib/pterodactyl/volumes` (veya ayardaki `volume_root`)
- `git`, `docker` CLI
- Tek node / volume’lar panel host’unda

## Kullanım

1. `blueprint -install prmeggupdater`
2. Admin → **Egg Updater**
3. Profil seç → Önizle → Dry-run → Uygula

## Yeni egg profili

`data/profiles/my-egg.json` ekle:

- `match.egg_ids` / `docker_image_contains` / `volume_marker`
- `source.repo`
- `sync.files` / `sync.dirs`
- `patch` (opsiyonel)
- `restart.mode = docker_name_uuid`
