# Next.js example

An illustrative sketch (TypeScript, app router), not a complete app. Copy the
files into your project.

- `app/drupal-preview/page.tsx`: the preview route. Reads `path`, `token`,
  `revision` and `edit`, fetches the route over GraphQL with `X-HFE-Preview-Token`
  and loads `client.js` only when `edit=1`.
- `components/Editable.tsx`: adds `data-hfe` only in edit mode and handles `hfe:show`.
- `app/api/revalidate/route.ts`: checks `X-HFE-Revalidate-Secret` and revalidates
  the tags `type:uuid` and `type` of each entity. Tag cached loads with
  ``cacheTag(`node:${page.uuid}`)`` in a `'use cache'` loader (Cache Components:
  the uuid is only known after the route lookup), and listings, and lookups
  that found nothing, with the type.

Set `DRUPAL_URL` (public Drupal URL), `DRUPAL_GRAPHQL_URL` and
`HFE_REVALIDATE_SECRET` (same value as the Drupal `settings.php` secret).
Add these headers for `/drupal-preview` in `next.config`:
`Content-Security-Policy: frame-ancestors <drupal-origin>` and
`Referrer-Policy: no-referrer`.

This is an uncompiled sketch; its GraphQL query assumes `graphql_compose_routes`.
With Cache Components the preview route needs a `<Suspense>` above it, for
example in the layout, as it reads `searchParams`.

If you gate the preview route on `draftMode()`: `next dev` sets the draft
cookie with `SameSite=Lax`, so the browser does not send it inside the
cross-site Drupal iframe and the check fails locally. Production builds set
`SameSite=None; Secure`. The example relies on the preview token instead.
