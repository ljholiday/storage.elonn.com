# Storage

Storage is the Resource byte service for Elonn. It owns stored Resource bytes, Resource metadata, integrity digests, and byte retrieval.

Storage does not own Paint documents, Social photos, Maps tiles, World Objects, avatars, previews, or attachments. Those services own their domain objects and may reference Resources.

Every independently created Resource receives an independent `resource:<32 hex>` identifier, even when its bytes match another Resource. SHA-256 is byte integrity metadata and never determines Resource identity. Replacing or reuploading content creates a new Resource. Storage never returns internal filesystem paths.

## Local Setup

1. Create database `elonn_storage`.
2. Run `php scripts/migrate.php`.
3. Copy `.env.example` to `.env` and set database credentials plus service tokens.
4. Run `./test.sh`.

## Migrations

Run schema changes with:

```bash
php scripts/migrate.php
php scripts/migrate.php status
```

Do not edit an applied migration. Add a new one instead.

## Routes

- `GET /health`
- `GET /ready`
- `GET /`
- `GET /administrative-interface`
- `GET /metrics`
- `POST /resources`
- `GET /resources`
- `GET /resources/{id}/metadata`
- `GET /resources/{id}/content`
- `PUT /resources/{id}`
- `DELETE /resources/{id}`
- `POST /storage/call`

Resource operations require first-party service authentication. `demo.elonn` (`demo.elonn.local`/
`.com`) is one such caller: it publishes narration audio as `audio/wav` Resources via
`POST /resources` and fetches them back at request time via `GET /resources/{id}/content`
(`demo.elonn.local` README, "Narration audio") -- never a filesystem or deployment dependency
between the two Services.
