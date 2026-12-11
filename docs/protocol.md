# Editing protocol v1

The Drupal host page (the node View tab) embeds the frontend preview in an
iframe and talks to `client.js` in it with `postMessage`. Every message has
`v: 1`; messages with another version, origin or source are ignored.

| Direction | Type | Payload |
|---|---|---|
| frontend to Drupal | `hfe:ready` | `{targets: [{id, lang}], path, page}`; `path` is the page's `path` query parameter, or `null`; `page` is a random id, one per page load |
| frontend to Drupal | `hfe:action` | `{target, lang, action}`; action is `edit`, `up`, `down`, `delete`, `add-before`, `add-after` or `duplicate` |
| frontend to Drupal | `hfe:navigate` | `{path}`, a same-origin path (parsed with `URL`, not matched) |
| Drupal to frontend | `hfe:describe` | `{targets: [{id, lang, label, actions: [{id, label, disabled}]}]}` |
| Drupal to frontend | `hfe:show` | `{path, token}` |
| sidebar to host (same origin) | `hfe:live` | `{path}`, only `^/(?:[a-z]{2,3}(?:-[a-z0-9]+)?/)?node/preview/[\w-]+/full$` (language prefix allowed) |
| sidebar to host (same origin) | `hfe:saved` | `{}` |

`client.js` sends `hfe:ready` once targets exist and again when new ones appear
(it observes DOM mutations). A page that loads before `client.js` listens
misses `hfe:show`: when `hfe:ready` reports another path than the one Drupal
sent last, Drupal sends that one again, once, unless the same `page` reported
before: that page listens already, and its report crossed `hfe:show`. A page
that reloads for `hfe:show` sends no more `hfe:ready`: the path it would report
is stale. Labels
and actions in `hfe:describe` come from Drupal, already translated and filtered
by access. `hfe:navigate` keeps the host's route in sync when a visitor follows
an internal link.

## Targets

    target = entity_type ":" uuid [ ":" field_name ]
    ^([a-z_]+):([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})(?::([a-z0-9_]+))?$

Set on elements as `data-hfe`; the language is `data-hfe-lang` on the element
or an ancestor, else `<html lang>`.

## Routes

| Route | Purpose |
|---|---|
| `/headless-frontend-editing/client.js` | the overlay client (public, max-age=300, ETag) |
| `/headless-frontend-editing/describe` | POST, CSRF header; describes targets |
| `/headless-frontend-editing/token` | POST with `X-CSRF-Token`; fresh preview token for the signed-in editor |
| `/headless-frontend-editing/edit/{langcode}/{target}` | the edit form in the sidebar |
| `/headless-frontend-editing/saved` | shown after saving |
| `/headless-frontend-editing/paragraph/{uuid}/…` | submodule: add, delete; move and duplicate are POST with `X-CSRF-Token` and `?root=` (the page being edited), and save at once |
| `/headless-frontend-editing/sections/{langcode}/{target}` | submodule: page layout, reorders the sections of an entity target |

## Soft navigation

On `hfe:show` the client dispatches a cancelable `hfe:show` event on `window`
with `detail: {path, token}`. Without `preventDefault()` it replaces the `path`
and `token` query parameters and reloads.
Drupal reuses a token for 5 of its 10 minutes, so two `hfe:show` can carry the
same path and token: a handler shows the page again anyway, it does not skip an
unchanged URL.

## Frontend requirements

1. A preview route (default `/drupal-preview`) reading `path`, `token`,
   `revision` and `edit`, rendered uncached, sending `X-HFE-Preview-Token` to
   the JSON:API or GraphQL endpoint only. The token is read-only: GraphQL
   mutations and persisted queries get 403, JSON:API writes run as anonymous.
2. With `edit=1` only: `data-hfe` attributes and `client.js`.
3. `Content-Security-Policy: frame-ancestors <drupal-origin>` and
   `Referrer-Policy: no-referrer` on that route.
4. A revalidate endpoint checking `X-HFE-Revalidate-Secret`. Body:
   `{"entities":[{"type","uuid","langcode","path"?}]}`. Key the cache on
   `type:uuid`, the string of the entity's `data-hfe` target: it reaches every
   page that shows the entity, the front page at `/` included. `path` is a hint
   for frontends that cache per URL: the page of that translation (alias and
   language prefix, without host or Drupal's base URL), only for entities with
   a page of their own: not for menu links, whose canonical URL is their edit
   form.
