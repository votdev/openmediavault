# OMV REST API — Design & Plan

Status: v12 (thin slice implemented and re-verified in the VM; corrections to session
timeout, `PUT` semantics, D16, D21 and the OpenAPI file location; ideas added).
Next: decide D21 and ideas I1-I3, build the rest of the pilot (session verify,
UserMgmt CRUD, System, Config), then OpenAPI.

## Thin slice (implemented)
`POST`/`DELETE /api/session` and `GET /api/users/{name}`: `api/index.php`, `Server`,
`Router`, `Route`, `Request`, `Schema`, `ValidationException`, `RpcBridge`,
`ResourceAbstract`, session and usermgmt resources, `rest` entrypoint in
`serviceabstract.inc`, nginx location, unit tests.
Verified in the VM: 200, 204, 400, 401, 403, 404, 405 with `Allow`, 409, 415 and 422,
login/logout, auth by cookie and by header, charset parameter, HEAD, `/api` exact,
duplicate-route 500 and its log entry.
`POST /api/session/verify` and the rest of the pilot follow later; `verify` gets unit
tests only: core never issues a challenge and no MFA plugin was found in the VM.
VM note: installing an `openmediavault` package without the REST API overwrites the
nginx template, `globals.inc` and `serviceabstract.inc`. `/api` then answers 301/302
from nginx; copy or patch the three files again and deploy `nginx`.

## Objective
REST API under `/api` in PHP, parallel to the existing RPC interface (`rpc.php`).
Long-term it replaces RPC. Runtime stays PHP; no Python/FastAPI service, no framework,
no new libraries.

## Requirements (from user)
- Real resource paths (`/api/users/{name}`), not RPC-shaped URLs.
- GET=read/list, POST=create/action, PUT=update, DELETE=delete.
- Reads via query string, writes via JSON body.
- REST-conformant responses.
- REST is externally independent of RPC: own schemas, own validation, no RPC knowledge
  in route metadata/OpenAPI/validator. Internal RPC usage is an implementation detail.
- omv-engined stays; nginx + php-fpm stay the HTTP stack.
- RPC remains for compatibility until the frontend has migrated.
- Pilot: `UserMgmt` + `System` (+ session, config apply).
- If a lib is ever needed: Debian package first, else vendor dir like `openmediavault-k8s`.

## Decisions
| # | Decision | Why |
|---|----------|-----|
| D1 | REST handlers may call RPC internally via thin helper `OMV\Rest\RpcBridge` (wraps `Rpc::call(..., MODE_LOCAL\|MODE_REMOTE)`). | Migration path; same dispatch core/context as `rpc.php`; invisible to clients. |
| D2 | Auth = existing PHP session, by cookie (`OPENMEDIAVAULT-SESSIONID`, SameSite=Strict, HttpOnly) or header `X-OPENMEDIAVAULT-SESSIONID`. | Reuse PAM login, MFA, rate limiting. `Session::start()` already reads the header. |
| D3 | New entrypoint `rest`. `isMethodAllowed()` default branch accepts `rpc` and `rest`; allowlisted methods stay locked. | Same permission surface as WebGUI. |
| D4 | REST-native responses now (no `{response,error}` wrapper). | No clients yet → free now. |
| D5 | Login via REST in pilot: `POST/DELETE /api/session`, `POST /api/session/verify`. | Standalone curl/script use. |
| D6 | Config dirty/apply/revert in pilot. | Setters only mark modules dirty; without apply REST writes never take effect. |
| D7 | **REST request handling in `OMV\Rest\Server`**, not a `Proxy\Json` subclass. `RpcBridge` handles RPC-specific session auth/commit/context. | `Proxy\Json::handle()` hardcodes `Rpc::call`; handlers must be free to do anything. |
| D8 | Router in `usr/share/php/openmediavault/rest/router.inc` (`OMV\Rest\Router`). | Autoloaded, unit-testable. |
| D9 | Users/groups addressed by `{name}` (URL-encoded). | Human-readable resource URLs. |
| D10 | Non-resource actions are **five fixed routes** `POST /api/system/actions/{reboot,shutdown,standby,suspend,hibernate}`; no `{action}` parameter, no whitelist. | Router answers 404 for anything else; each route has its own body schema; OpenAPI needs no special case. |
| D11 | Pilot first (~25 routes), then broaden. | |
| D12 | Migration status tracked in this file, not in code. | YAGNI. |
| D13 | **Declarative resource classes** (FastAPI `APIRouter` idea) with **PHP-array schemas written literally in the `Route` declaration** in `routes()`, no schema-returning methods, no JSON files, no PHP attributes/reflection. One class per resource with `routes()` + handler methods. | Schema is read directly at the route; reuses `OMV\Json\Schema` and future OpenAPI generator; no mini-Pydantic. |
| D14 | **OpenAPI 3.1** at `GET /api/openapi.json`, generated from REST route metadata + REST schema arrays. No docs UI bundled. | Documentation, TS client for Angular migration. |
| D15 | **Error body has `details`** with field errors (`{loc, msg}`), FastAPI-422 style. | Actionable API errors. |
| D16 | **No version prefix for now.** `Router::BASE_PATH` is `/api`; route paths are relative to it. Changed to `/api/v1` when the API is declared externally stable, before the first foreign client. After that breaking changes only as `v2`. | No external users; UI+API ship together like RPC (never versioned). |
| D17 | **REST validates input independently before any handler/RPC call** using its own schemas. RPC methods still validate with `rpc.*` as second gate. Duplication accepted. | REST/RPC independent from outside; simplifies later RPC removal. |
| D18 | Generic `Route` contains **no service/method/RPC fields**. Handler methods call `RpcBridge::call()` during migration. **No `RpcBridgeRoute` subclass.** | Avoid temporary route DSL that must be rewritten/removed later; migration only replaces handler bodies. |
| D19 | Body schemas are strict: `additionalProperties: false`, implemented by overriding `checkProperties()` in `OMV\Rest\Schema`. `OMV\Json\Schema` is not modified. | Typos/unknown fields rejected; RPC validation cannot be affected. |
| D20 | **Stay on PHP**, no Python/FastAPI runtime. | One runtime for engined/config/Salt/session/plugins; no second backend/session/auth/deployment stack; Python only optional dev tooling. |
| D21 | **Open, decide now:** how `config/apply` runs (recommendation see Config). | Not part of the slice; restart of nginx/php-fpm during apply is untested. |
| D22 | Missing accounts → 404 is decided in REST: if the RPC fails with 500, the handler checks `\OMV\System\User`/`Group` `exists()`. System accounts follow the RPC: `GET` → 200, `PUT`/`DELETE` → 500 (see I7). No RPC changes. | RPC change rejected (~187 `throw` in engined RPCs, no `HttpErrorException` before). The RPC runs first, so non-admins still get 403. |
| D23 | **Revocable API tokens** (`Authorization: Bearer`, only under `/api`, stored as hash, role determined per request) as a stage after the pilot and before `v1`. Session auth stays. **No JWT.** | Expected from an API offered to others; no stored admin password, works unattended despite MFA. JWT would need server state again for revocation and idle timeout. |
| D24 | Resources live in `usr/share/openmediavault/rest/` (outside the PHP library and docroot), namespace `OMV\Rest\Resource`. `OMV_REST_DIR` lists the directory; all `.inc` files are loaded and every `OMV\Rest\ResourceAbstract` subclass is instantiated and registered automatically. | Keeps application logic out of `usr/share/php/openmediavault/`; adding a plugin resource only needs an `.inc` file. |
| D25 | **HEAD** matches GET routes via `Router::match`, runs the same handler and returns status/headers without body. 204 and HEAD responses omit the `body` key; `send()` prints a body only if present. `Allow` includes `HEAD` when `GET` is allowed. | HTTP conformance without a second handler declaration. |
| D26 | **Duplicate routes fail fast:** `Router` throws in its constructor on the same method + normalized path pattern (e.g. `/x/{a}` vs `/x/{b}`), mirroring engined's duplicate RPC service check. No silent first-wins like FastAPI. All `/api` requests return 500 until fixed, and the 500 is logged. | A silently unreachable route is harder to find than a loud failure. |
| D27 | Every status ≥ 500 is logged via `error_log` as `METHOD PATH (user=username): <exception>` (message + trace); 4xx are not logged. `OMV\BaseException` 5xx return their message, unexpected exceptions return generic `Internal Server Error` without trace. `Server::errorResponse()`/`sendError()` are the single error path. | Server-side diagnosis (including duplicate routes and RPC 500s) without leaking traces to clients. Traces contain no arguments (e.g. passwords) because `zend.exception_ignore_args = On` in the PHP configuration; keep it on. |

## Architecture
```
Client ─► nginx `location ^~ /api/` + `location = /api` ─► php-fpm ─► api/index.php (~80 lines)
  method POST/PUT/PATCH → require Content-Type `application/json` (parameters
    like charset allowed, media type parsed like rpc.php; else 415)
  → load docroot rpc/*.inc → ServiceManager init → DataModel\Manager->load()
  → load `OMV_REST_DIR/*.inc`, collect ResourceAbstract subclasses' routes
  → Session::start() → (new OMV\Rest\Server(new Router($routes)))->handle()
  catch → Server::sendError() → REST error JSON + HTTP status; status >= 500
    logged as `METHOD PATH (user=username): <exception>` (message+trace)

OMV\Rest\Server:
  Router::match(method, raw path from REQUEST_URI without query) → Route |
    HEAD maps to GET | 404 (incl. trailing slash, empty segments) | 405 + Allow
  update last access if authenticated (an expired session was already emptied by
    Session::start())
  auth check: Route::isPublic() (session login/verify) or authenticated → else 401
  Router::createRequest(route) → path decode/validate, query coerce/validate,
    JSON body decode + schema validate (422 details), merge → Request
  invoke Route handler(Request) → response value
  write status (200/201/202/204) + body (omitted for 204 and HEAD) +
    no-cache headers
  Router constructor rejects duplicate routes (method + normalized path)

OMV\Rest\Route (REST-only metadata):
  method, path, pathParams schema, query declarations, body schema, status,
  public flag, handler callable

Resource classes (OMV\Rest\Resource\* in `usr/share/openmediavault/rest/`):
  extend OMV\Rest\ResourceAbstract, discovered via get_declared_subclasses()
  routes(): Route[]  +  handler methods
  schemas are PHP array literals inline in each Route declaration
  implemented: Session (login/logout), UserMgmt (GET user); others planned

Handler during migration:
  return RpcBridge::call("UserMgmt", "setUser", $request->params());

OMV\Rest\RpcBridge:
  if service not local in ServiceManager: validateAuthentication, validateUser,
    Session::commit() (same as Proxy\Json lines 86-99), but commit only if
    session_status() === PHP_SESSION_ACTIVE: a second session_commit() returns
    false → Session::commit() throws 500, and handlers may call RPCs repeatedly
  context = Rpc::createContext(username, role, ["entrypoint" => "rest"])
  Rpc::call(service, method, params, context, MODE_LOCAL | MODE_REMOTE)
```
`Rpc::call` unsets `entrypoint` after the check (rpc.inc:111) → nested calls internal.
`omv-engined` (line 601) re-checks `rest` entrypoint via same `isMethodAllowed`.
Invalid REST input never reaches the handler/RpcBridge (`validation before dispatch`).

## Resource / Route declaration (D13, D17, D18)
Schemas live in PHP as arrays in the existing OMV JSON-schema dialect (`required: true`
per property, `format`, `enum`, etc.), consumed by `OMV\DataModel\Schema`. No separate
JSON files. No attributes/reflection layer.

```php
final class UserMgmt extends \OMV\Rest\ResourceAbstract
{
    public function routes(): array
    {
        return [
            new Route(
                "GET", "/users", [$this, "listUsers"], 200,
                query: [
                    "start"     => ["type" => "integer", "default" => 0],
                    "limit"     => ["type" => ["integer", "null"], "default" => null],
                    "sortfield" => ["type" => ["string", "null"], "default" => null],
                    "sortdir"   => ["type" => ["string", "null"], "default" => null,
                                    "enum" => ["asc", "ASC", "desc", "DESC", null]],
                    "search"    => ["type" => ["string", "integer", "null"], "default" => null],
                    "detail"    => ["type" => "string", "default" => "basic",
                                    "enum" => ["basic", "full"]],
                ],
            ),
            new Route(
                "PUT", "/users/{name}", [$this, "updateUser"], 200,
                pathParams: ["name" => ["type" => "string", "format" => "username"]],
                body: [
                    "type" => "object",
                    "additionalProperties" => false,
                    "properties" => [
                        "groups" => ["type" => "array",
                                     "items" => ["type" => "string"],
                                     "required" => true],
                        "password" => ["type" => "string",
                                       "format" => "no-multi-line"],
                        // ... email (email|empty oneOf), comment, shell,
                        // sshpubkeys, ...
                    ],
                ],
            ),
        ];
    }

    public function updateUser(Request $request): mixed
    {
        $params = $request->params();
        // `setUser` creates missing users, so fail with 404 first.
        $this->getExistingUser($params['name']);
        return RpcBridge::call(
            "UserMgmt",
            "setUser",
            $params + ["password" => ""]
        );
    }
}
```

Rules:
- Request path comes from the raw `REQUEST_URI` without the query string; strip the
  `/api` prefix, split on `/` first, then `rawurldecode` each segment (so `%2F`
  cannot create a segment). No dot-segment or slash normalization: trailing slash
  and empty segments → 404.
- Schemas are separate for create vs update: `POST /users` / `POST /groups` body
  schemas require `name` and allow optional `uid` / `gid`. `PUT /users/{name}` /
  `PUT /groups/{name}` exclude `name`, `uid`, `gid` (closed object → 422
  `body.<field>`). `PUT /users/{name}` makes `password` optional and defaults it to
  `""` in the handler (keep existing password). Request params merge path values +
  validated query (with defaults) + body; handler/RpcBridge receives `name` from
  the path. Names must not collide: the router merges path over query over body and
  silently drops the other value (see I1).
- Required fields of write bodies must satisfy the RPC schema, no drift:
  - `POST /users`: `name`, `groups`, `password`, `email`, `disallowusermod`,
    `sshpubkeys` required; `uid`, `comment`, `shell` optional.
  - `PUT /users/{name}`: `groups`, `email`, `disallowusermod`,
    `sshpubkeys` required; `password` optional (default `""` = keep); no `name`,
    `uid`. Not a full replacement: `setUser` keeps `comment` and `shell` if omitted,
    and an empty `groups` array does **not** remove the groups (`--groups` is only
    passed if not empty). Document it or fix the RPC before building the route.
  - `POST /groups`: `name`, `comment`, `members` required; `gid` optional.
  - `PUT /groups/{name}`: `comment`, `members` required; no `name`, `gid`.
  - `PUT /system/time`: `timezone`, `ntpenable`, `ntptimeservers` required;
    `ntpclients` optional.
  - `PUT /usermgmt/settings`: `enable`, `sharedfolderref` required.
- Missing resources (D22): one helper per type (`getExistingUser`, `getExistingGroup`)
  calls `getUser`/`getGroup`; on an error with status 500 and `exists() === false` it
  throws `HttpErrorException(404)`, otherwise it rethrows. `GET` returns its result.
  `PUT` calls it first, because `setUser`/`setGroup` would silently create the account.
  `DELETE` also calls it first and passes errors of `deleteUser`/`deleteGroup` through:
  mapping them would answer 404 if a step after `userdel` fails.
- System accounts follow the RPC: `GET` returns them (`root` → 200), `PUT`/`DELETE`
  are refused with 500 and the message passes through (see I7).
- Body defaults are applied by the handler (`$params + [...]`); the router fills
  defaults for query parameters only.
- Query: coerce raw strings per declared type (int/null) then validate via schema;
  missing → declared default (always populated into `$request->params()`, including
  `null`, so RPCs like `getUserList` work); non-coercible/invalid → 422 with
  `query.<field>` detail; multiple values / array syntax (`?start[]=5`) is not a
  string → 422 `query.<field>`, never 500; unknown query keys ignored.
- Path params validated with their schema (e.g. username format) → 422 `path.name`.
- Body JSON: routes without a `body` schema ignore any body; routes with a `body`
  schema treat empty body `""` as `{}` (validation rejects if required fields are
  missing; optional-only routes like `config/apply`, `config/revert`, `actions/*`
  work without `-d '{}'`). Decode via `json_decode($raw, false)`, reject top-level
  `[]`/scalars as 422, **validate the decoded objects**, and only then convert to an
  assoc array for the handler (the validator requires `is_object()`, assoc arrays
  fail). Unknown fields rejected recursively wherever `additionalProperties: false`
  is set.
- DELETE has no body and status 204 (handler return ignored).
- Actions (D10): `reboot`, `shutdown`, `standby` have a body schema with optional
  `delay >= 0` (handler default `0`). `suspend` and `hibernate` have a closed body
  schema without properties, so `delay` is a normal 422 `body.delay`. Such a schema
  must declare `"properties" => []`; without it every request fails with 500.
- Schemas are inline array literals in the `Route` declaration; no
  `userUpdateSchema()`-style methods. Shared fields between create/update may be
  repeated.

## Validation & errors (D15, D17, D19)
- REST validation happens in REST layer using `OMV\Rest\Schema extends \OMV\DataModel\Schema`.
  It invokes `validateType($value, $this->getAssoc(), $rootPrefix)` (`body`, `query`,
  `path`). `$value` must be an object: body as decoded, query/path cast via `(object)`.
  - Overrides `checkProperties()`: first checks missing required fields and unknown
    fields (if `additionalProperties === false`) and reports the **field** as `loc`
    (`body.email`; the parent would only report `body`), then calls the parent.
  - All other messages start with `<path>: `; that prefix becomes `loc`, the rest `msg`.
  Error format:
  ```json
  {"error": {"code": 422, "message": "...",
             "details": [{"loc": "body.email", "msg": "The value ... is not an email."}]}}
  ```
  - `loc` prefixes: `body.*`, `query.*`, `path.*` (nested paths via `.` / `[i]`).
  - `OMV\Json\Schema` stops on the first failure, so `details` contains the first
    failing field (no multi-error rewrite of `OMV\Json\Schema`).
  - Details are built directly from REST schema validation, not parsed from RPC messages.
  - Malformed JSON body → 400; POST/PUT/PATCH without `Content-Type:
    application/json` → 415. GET/HEAD/DELETE have no content-type requirement.
  Media type parsed like `rpc.php`: split at `;`, trim, lowercase, so
  `application/json; charset=utf-8` is accepted.
  - Missing/invalid auth → 401 (checked before schema validation for non-public routes);
    role checks in RPC methods → 403.
  - Unknown route → 404; known path wrong verb → 405 + `Allow` header (includes
    `HEAD` when `GET` is allowed).
  - Duplicate route → `OMV\Exception` while building routes → 500 for every
    `/api` request, logged by the 5xx error path.
  - RPC errors pass through with their `getHttpStatusCode()` and message; no `details`;
    no stack trace. Every status ≥ 500 is logged server-side (`error_log`) with
    message+trace, method, path and user; 4xx are not logged. Unexpected
    exceptions (not `OMV\BaseException`) respond generic 500 without trace. If RPC
    rejects input REST accepted, that's schema drift (400 leaks).
- Success: raw handler return value as JSON. GET/PUT/actions/login/verify 200,
  POST create user/group 201, background start 202, DELETE 204 (empty body).
  HEAD returns status/headers without body; 204 also omits body.
  Headers like `Proxy\Json`: no-cache.
- Create pre-check is handler logic, not route metadata: handler uses the helper;
  success → 409, **404 → create**, any other error is rethrown. If engined is down and
  the account is missing, the helper reports 404 and the following create fails with
  500, so nothing is created. Non-atomic, accepted.

## OpenAPI (D14, step 2 right after pilot)
- `GET /api/openapi.json` (`public: true`), OpenAPI 3.1 (JSON Schema 2020-12).
- Generated from `Route` objects + REST schema arrays (no `rpc.*`, no
  `OMV\DataModel\Manager`).
- Convert OMV dialect: collect `"required": true` per property → `"required": [...]`
  array on object; strip per-property `required`. `additionalProperties: false`,
  `oneOf`, `enum`, formats passed through. Drop `"type": "any"` (not valid in 2020-12;
  no `type` means any), used by `challengeresponse`.
- Path params from `pathParams`; path params are not part of body schemas by design.
- Query params from `query` declarations (types, defaults, enum); path params typed.
- Security schemes `cookieAuth` (apiKey in cookie `OPENMEDIAVAULT-SESSIONID`) and
  `headerAuth` (apiKey in header `X-OPENMEDIAVAULT-SESSIONID`); public
  routes (session login/verify, openapi.json) get `security: []`.
- An empty `properties` array must be encoded as `{}`, not `[]`.
- The generator is framework code (PHP library); only the small resource with the route
  belongs to `OMV_REST_DIR`. It needs the collected routes of all resources, which
  `api/index.php` does not hand to resources yet.
- No Swagger UI assets bundled; spec consumable by any tool.

## Security rules
1. **CSRF:** POST/PUT/PATCH require `Content-Type: application/json` (also bodyless)
   → 415. Reasoning in `rpc.php` lines 28-32 (same-host other ports get the cookie).
   DELETE needs no such check: cross-origin DELETE always triggers a CORS preflight,
   which is answered with 405 and no CORS headers (verified). Never add a method
   override (`X-HTTP-Method-Override`, `_method`), it would bypass this.
2. **GET never mutates.** Only read methods bound to GET.
3. API design, not a security boundary (an admin can run root commands anyway):
   actions are fixed routes, `config/revert` offers no `filename`.
4. **Independent REST validation before dispatch**, after auth check on non-public
   routes; unknown body fields rejected; path/body separation as above.
5. **POST create must not overwrite:** handler pre-check → 409. Non-atomic (acceptable).
6. Role checks stay in RPC methods (`validateMethodContext` → 403) during migration.
7. No traces in responses.

## Pilot routes
### Session (login/verify public; logout requires auth → 401 if unauthenticated)
POST `/api/session` → Session.login ·
POST `/api/session/verify` → Session.verify ·
DELETE `/api/session` → Session.logout
REST schemas: own login/verify schemas (username/password/challengeresponse).
Status mapping in the handlers (both RPCs use 400 for two different cases):
- login: session already authenticated as another user → **409** before calling the RPC;
  a remaining 400 means wrong credentials → **401**
- verify: 400 → **401** (wrong challenge response). No 409: `login` refuses a pending
  login for another user and `initialize()` clears it.
- 429 (rate limit) passes through. The RPC itself keeps 400: the WebGUI interceptor
  treats 401 as "session expired" and would hide the login error message.
Login/verify responses include `sessionid` for external callers (header auth,
commit 4cdd9010ef).

### UserMgmt (ADMIN)
GET/POST `/api/users` · GET/PUT/DELETE `/api/users/{name}` ·
GET/POST `/api/groups` · GET/PUT/DELETE `/api/groups/{name}` ·
GET/PUT `/api/usermgmt/settings`
Handlers use RpcBridge: getUserList/getUser/setUser/deleteUser/getGroupList/getGroup/
setGroup/deleteGroup/getSettings/setSettings. Separate create/update body schemas;
missing user/group → 404; `PUT` password optional (defaults `""`), no `uid`/`gid`.

### System
GET `/api/system` (getInformation, authenticated) ·
GET/PUT `/api/system/time` (getTimeSettings/setTimeSettings) ·
PUT `/api/system/date` (setDate, body timestamp int) ·
GET `/api/system/timezones` · `/shells` · `/cpu` · `/diagnostic` ·
GET `/api/system/top` (no query; handler always passes `format: "json"`) ·
POST `/api/system/actions/reboot` · `/shutdown` · `/standby` (optional `delay`) ·
POST `/api/system/actions/suspend` · `/hibernate` (no fields)

### Config
GET `/api/config/dirty` (isDirty) ·
POST `/api/config/apply` (**open, D21**; `modules` default `[]`, `force` default `false`) ·
POST `/api/config/revert` (revertChanges, sync; no fields, handler passes `filename: ""`)
**Never expose** Config.get/set/delete/getlist.

### config/apply and tasks (open, D21)
`applyChangesBg` = `callMethodBg("applyChanges")`: engined forks and returns the status
file path; the admin check runs only in the child. The WebGUI polls `Exec.getOutput`,
which deletes the status file after success; after a failure the file stays and the
call throws 500. `Exec.isRunning` deletes the file of a finished process too, so no
existing RPC is read-only. Options:
- background with `Exec.getOutput`: no new RPC, success readable once, GET mutates
  (breaks security rule 2), admin check in the handler needed
- **recommended:** background with new read-only `Exec.getStatus`: `POST` → 202 +
  `Location: /api/tasks/{id}`, `GET /api/tasks/{id}` is repeatable and survives a lost
  response. `{id}` is the base name of the status file, never a path. Needs an admin
  check in the handler and a cleanup of finished status files (`DELETE` or by age).
- synchronous: no task route, no second check, longer nginx timeout, 180s engined
  limit; the client loses the result if the apply restarts nginx/php-fpm

### Excluded from pilot
authUser, verifyChallenge (behind Session), import*, *ByContext, enumerate*, noop,
getCpuGovernors, all `*Bg` variants except applyChangesBg, task output/stop/list.

## Files
### New
| File | Content | Status |
|------|---------|--------|
| `var/www/openmediavault/api/index.php` | bootstrap + content-type + resource discovery + catch | implemented |
| `usr/share/php/openmediavault/rest/server.inc` | `Server`: auth check, dispatch, response, error logging | implemented |
| `usr/share/php/openmediavault/rest/router.inc` | match, HEAD, duplicate check, extract, coerce, validate | implemented |
| `usr/share/php/openmediavault/rest/route.inc` | `Route` metadata value object | implemented |
| `usr/share/php/openmediavault/rest/request.inc` | `Request` with validated params | implemented |
| `usr/share/php/openmediavault/rest/validationexception.inc` | 422 exception with `details` | implemented |
| `usr/share/php/openmediavault/rest/resourceabstract.inc` | abstract base class for auto-discovered resources | implemented |
| `usr/share/php/openmediavault/rest/schema.inc` | root `loc` prefix, `checkProperties()` override | implemented |
| `usr/share/php/openmediavault/rest/rpcbridge.inc` | thin `Rpc::call` bridge helper | implemented |
| `usr/share/openmediavault/rest/{session,usermgmt}.inc` | routes + schemas + handlers | implemented |
| `usr/share/openmediavault/rest/{system,config}.inc` | routes + schemas + handlers | planned |
| `usr/share/php/openmediavault/rest/openapi.inc` | OpenAPI generator (step 2) | planned |
| `usr/share/openmediavault/rest/openapi.inc` | resource with the `GET /openapi.json` route (step 2) | planned |
| `usr/share/openmediavault/unittests/php/test_openmediavault_rest_router.php` | matching/validation/coercion/HEAD/duplicates | implemented |
| `usr/share/openmediavault/unittests/php/test_openmediavault_rest_server.php` | statuses/errors/auth flow/logging | implemented |

### Modified
| File | Change |
|------|--------|
| `usr/share/php/openmediavault/rpc/serviceabstract.inc` | default `isMethodAllowed()` accepts `rpc` and `rest` + docblock |
| `usr/share/openmediavault/unittests/php/test_openmediavault_rpc_serviceabstract.php` | `rest` allowed plain / denied download |
| `usr/share/php/openmediavault/globals.inc` | `OMV_REST_DIR` (`/usr/share/openmediavault/rest`) |
| `srv/salt/omv/deploy/nginx/files/site-webgui.j2` | `location = /api` and `^~ /api/` with fastcgi + cookie_secure |
| `debian/changelog` | entry |

nginx sketch:
```
location = /api {
    fastcgi_pass unix:/run/php/php8.4-fpm-openmediavault-webgui.sock;
    fastcgi_read_timeout {{ fastcgi_read_timeout }};
    include fastcgi.conf;
    fastcgi_param SCRIPT_FILENAME $document_root/api/index.php;
{%- if config.enablessl | to_bool and config.forcesslonly | to_bool %}
    fastcgi_param PHP_ADMIN_VALUE session.cookie_secure=On;
{%- endif %}
}
location ^~ /api/ {
    fastcgi_pass unix:/run/php/php8.4-fpm-openmediavault-webgui.sock;
    fastcgi_read_timeout {{ fastcgi_read_timeout }};
    include fastcgi.conf;
    fastcgi_param SCRIPT_FILENAME $document_root/api/index.php;
{%- if config.enablessl | to_bool and config.forcesslonly | to_bool %}
    fastcgi_param PHP_ADMIN_VALUE session.cookie_secure=On;
{%- endif %}
}
```
`^~` needed: `\.php$` regex location would otherwise win. The exact `= /api` is
needed because `^~ /api/` does not match `/api`; without it nginx falls into
`location /` and `error_page 404` redirects to the SPA (`/#/404`).

## Tests
Router/route (no HTTP):
- all pilot route definitions resolve; `Route` has no RPC fields
- `GET /users` → query defaults/coercion (`start=0`, `limit=null`); `?start=5&limit=10`
  → ints; `?start=abc` → 422 detail `query.start`; unknown query key ignored
- body validation: missing required field, wrong type, invalid username format,
  unknown field (`additionalProperties: false`, nested too) → 422 details with loc
- `PUT /users/alice` body without `name`/`uid`/`password` valid (handler defaults
  `password` to `""`); body with `name` or `uid` → 422; handler receives `name=alice`
  from path; missing user/group on GET/PUT/DELETE → 404; an error from
  `deleteUser`/`deleteGroup` passes through
- empty body allowed for bodyless/optional-body routes (`config/apply`, `config/revert`,
  `actions/suspend`); JSON `[]` rejected on object body schemas
- `POST /system/actions/getInformation` → 404; `actions/reboot` without body → `delay=0`;
  `actions/suspend` with `delay` → 422 `body.delay`
- `GET /system/top` handler receives `format=json` (no `format` query in REST);
  `GET /users` defaults `detail=basic`
- query array `?start[]=5` → 422 `query.start`, not 500
- minimal required body for each pilot write route validates; omitting any required
  field → 422 (covers user, group, time, settings)
- `Content-Type: application/json; charset=utf-8` accepted; `text/plain` → 415
  (VM only, the check is in `api/index.php`)
- path trailing slash / empty segment → 404; nginx `/api` exact returns JSON 404
  in the VM (not SPA redirect)
- unexpected exception → 500 without trace; logged
- missing required field → `loc` is `body.<field>`, not `body`; nested objects and
  non-empty query/path values validate (object cast)
- two `RpcBridge` calls in one request do not fail on the second session commit
- create: 404 from pre-check → create, 200 → 409, 500 → rethrown (no create)
- `POST /session` wrong credentials → 401, other user logged in → 409, 429 unchanged;
  `verify` wrong response → 401; `DELETE /session` unauthenticated → 401
- `config/revert` with `filename` → 422 (apply/task tests follow with D21)
- unknown path 404; wrong verb 405 + Allow (incl. HEAD); `%2F` stays one segment;
  non-`/api` paths rejected; duplicate routes rejected fail-fast
- invalid request never invokes handler (handler not called; spy/counter)
- config/schema drift: RPC-thrown 400 passes through without details
Server/response:
- success 200/201, DELETE 204 empty; HEAD without body; error JSON shape, no trace
- public route allowed unauthenticated; protected route 401 before validation
- 5xx logged with method/path/user, 4xx not logged; no session available → `user=-`
- duplicate route 500 exposes message and is logged
ServiceAbstract: `rest` allowed/denied.
RpcBridge mocked in handler tests.
Implemented thin-slice tests: router 14 tests (matching, HEAD, duplicates,
validation, resource discovery/routes, session schemas), server 14 tests
(statuses, HEAD, errors, logging, login/logout, missing user, user errors,
user success).
OpenAPI (step 2): valid JSON, all routes present, required-array conversion,
path params not in body, no rpc schemas referenced.
VM: login, CRUD user (create/update/delete), missing user → 404, non-admin → 403,
`root` PUT → 500 with message, auth by header, 415 without JSON content type, 422
details, logout.

## Verified facts
- `rpc.php`: 415 on non-JSON, loads docroot rpc/*.inc, ServiceManager, DataModel load,
  Session::start, catch → `getHttpStatusCode()`.
- `Proxy\Json::handle()`: getParams → validate → session timeout/auth + remote
  validateAuthentication/validateUser/commit (lines 86-99) → `Rpc::call` with context
  entrypoint → handleResponse (JSON wrapper). Hardcodes RPC; not subclassed.
- Session cookie: `OPENMEDIAVAULT-SESSIONID`, HttpOnly, SameSite=Strict; save_path
  `/run/openmediavault/sessions`; pool `openmediavault-webgui`.
- Session.login/verify/logout are local docroot services with rate limiting.
- `validateMethodParams` → HTTP 400 formatted `params.<field>: ...`;
  `validateMethodContext` → 403. `HttpErrorException(int $code, string ...$args)`.
- `OMV\Json\Schema` (draft-03 dialect): per-property `"required": true`, strict
  `is_integer`, `oneOf`, enum, pattern, formats; `checkProperties` currently ignores
  unknown properties (no additionalProperties handling). `OMV\DataModel\Schema` adds
  formats: uuidv4, fsuuid, devicefile, dirpath, ssh keys, pgppubkey, sharename,
  username, domainname, netbiosname, no-multi-line.
- Schemas: getuserlist/common.getlist (start int req, limit int|null req, sortfield/
  sortdir/search, detail enum basic|full); setuser requires name, groups, password,
  email, disallowusermod, sshpubkeys; setdate timestamp int req; reboot etc. delay int
  opt; applychanges modules+force; revertchanges filename.
- `Rpc::call`: local → isMethodAllowed (403) → unset entrypoint → callMethod; 404
  without MODE_REMOTE; remote via unix socket. Remote errors are rethrown as
  `TraceException` with message, code and HTTP status; the class is lost.
- Second `session_commit()` in one request returns `false` (tested with PHP CLI).
- REST `error_log` output reaches `/var/log/nginx/openmediavault-webgui_error.log`
  in the VM (php-fpm stderr forwarded by nginx), not `/var/log/php8.4-fpm.log`.
- `applyChangesBg` returns the full status file path; status file has `pid`, `running`,
  `startTime`, on completion `endTime`, `result`, `error {code,message,trace}`.
- WebGUI interceptor: 401 → revoke session + login page; 403/404/500 → notification
  with the message.
- Router probes in the VM: `/x/{id}` declared before `/x/list` wins for `/x/list`; a
  body field named like a path parameter is dropped; `?flag=true` fails for
  `boolean`; `?limit=` fails for `integer|null`.
- VM: unauthenticated `/api` requests (401) create a session and set a cookie.
- VM: non-admins get 403 for `GET /api/users/{name}`, also for their own account.
- VM, PHP CLI as `openmediavault-webgui` (not php-fpm): `System\User`/`Group`
  `exists()` and `isSystemAccount()` work.
- VM, over the engined socket as `openmediavault-webgui`: `getUser`/`getGroup` of a
  missing account → 500 `TraceException`; non-admin context → 403, also for missing
  accounts.
- `sessionid` in the login response and header auth: commit 4cdd9010ef (#1682).
- Autoloader `OMV\Foo\Bar` → `openmediavault/foo/bar.inc`; PHP 8.4; functions
  `json_encode_safe`/`json_decode_safe`; codebase uses no attributes; reflection
  only in helpers like `get_declared_subclasses()`.
- Style: PSR-12, 4 spaces, 79 cols. No git commit/push by agent.

## Rollout
1. Thin slice done. Then the rest of the pilot: `Session.verify`, UserMgmt CRUD,
   System, Config incl. config apply (D21).
2. OpenAPI endpoint generated from REST routes + schemas.
3. Broaden services; define plugin resource registration (deferred until here).
4. Remaining `*Bg` methods; extend tasks with output, stop/delete and list.
5. Migrate route logic from RPC into handlers/new service classes one route at a time;
   route declarations stay unchanged; RPC endpoints remain until frontend moved.
6. Angular frontend migrates to `/api` (generated TS client possible). The error
   interceptor must then not treat 401 from `/api/session*` as an expired session.
7. API tokens (D23).
8. When externally stable: prefix `v1`, then RPC removal (delete `RpcBridge` calls from
   handlers, RPC methods and `rpc.*` schemas).

## Ideas (proposals, not decided)
| # | Idea | Why | When |
|---|------|-----|------|
| I1 | `Router` constructor also rejects a route whose path, query and body parameters share a name. | Today one value is dropped silently; a developer error should fail like a duplicate route (D26). | before CRUD |
| I2 | Literal segments win over `{param}`, independent of the declaration order. | `/users/{name}` would hide a later `/users/import`. The duplicate check does not see this, and with plugins the order depends on file names. | before CRUD |
| I3 | `GET /api/session` returns username and permissions. | Lets a client check its session; non-admins have no other readable route for their own identity. | pilot |
| I4 | A way to poll without extending the session, like the RPC option `updatelastaccess: false`. | The WebGUI polls `System.getInformation` with it. Without it an open browser tab never logs out. | before the frontend migrates |
| I5 | Coerce `true`/`false` in queries for `boolean`, treat an empty value as `null` if allowed. | Boolean query parameters cannot be used at all today. | with the first route that needs it |
| I6 | Optional `summary` and `response` schema in `Route`. | Without response schemas the generated TS client has untyped results. | with OpenAPI |
| I7 | Handlers answer 403 for `PUT`/`DELETE` on system accounts (`isSystemAccount()`). | It is a client error; 500 is misleading and writes a stack trace to the log each time. | with CRUD |
| I8 | `Location` on 201/202, `Retry-After` on 429. | Standard headers clients can act on. Handlers cannot set headers yet, so this needs a small `Response` object. | with CRUD / D21 |
| I9 | Token requests start no PHP session; 401 sends `WWW-Authenticate`. | Otherwise every script call leaves a session file. | with tokens (D23) |
| I10 | Unit test: each REST body schema covers the required fields of its `rpc.*` schema (handler defaults excepted). | Finds schema drift in CI instead of as a 400 at runtime. Removed together with RPC. | with CRUD |
| I11 | Smoke test script with `curl` for a VM. | `api/index.php` and nginx are not covered by PHPUnit; the overwritten VM files were only noticed by hand. | pilot |
| I12 | Plan for file downloads and uploads (`download.php`, `import*`). | `Server` only sends JSON; RPC cannot be removed without it. | before RPC removal |

Considered and not recommended for now: collecting all validation errors (needs a
rewrite of `OMV\Json\Schema`), skipping only the colliding route (D26), ETag/caching
and PATCH (no client needs them).

## Open / risks
- API tokens: expiry, read-only tokens and who may create them are open (stage 7).
- REST schemas and `rpc.*` schemas are duplicated while both interfaces exist; drift
  only surfaces when RPC rejects REST-valid input (400 passes through). Cover pilot
  schemas with validation tests; migration replaces RPC validation eventually.
- `RpcBridge` duplicates the local/remote session auth/commit branching from
  `Proxy\Json`; keep in sync if that logic changes.
- `Session.login` response: `status` `authenticated|challengeRequired` (read from code).
- `rpc.php` content-type check splits at `;`, trims and lowercases, so parameters
  like charset are accepted.
- `DatabaseBackend::revert("")` restores the lowest revision; WebGUI sends
  `filename: ''` to `revertChangesBg`.
- nginx template: `location /` uses `try_files ... =404` and `error_page 404`
  redirects to `/#/404`; `location ^~ /api/` does not match `/api`.
- Slow methods (`getDiagnosticReport`, `getTopInfo`) limited by fastcgi_read_timeout 60s.
- 409 pre-check is not atomic.
- `config/revert` stays sync, but waits for the lock while an apply is running (504
  possible).
- Applying may restart nginx/php-fpm while a client polls; clients should retry. Check
  in VM.
- Most engined errors are plain `OMV\Exception` and therefore 500, also for client
  mistakes like an unknown shell or group. REST passes them through and logs them
  with a trace. Map them per route where it matters (I7), not in general.
- A plugin resource with a PHP error breaks all of `/api`, like a broken file in the
  docroot `rpc/` directory breaks `rpc.php`.
- No CORS: browser clients on another origin cannot call `/api`
  (SameSite=Strict cookie, JSON preflight unanswered). Server-side scripts are
  unaffected; decide later if browser clients need it (also relevant for tokens).
- Duplicate route fails fast: one colliding plugin route makes every `/api`
  request return 500 until removed (error is logged). Skipping only the
  colliding route would keep the API alive but leave a dead route; revisit if
  plugin resources make this too fragile.
- Plugin route/resource registration: `OMV_REST_DIR` auto-discovery exists, but
  no public plugin API/spec yet (stage 3).
- Strict unknown-body-field rejection is new REST behavior; no existing REST clients.
