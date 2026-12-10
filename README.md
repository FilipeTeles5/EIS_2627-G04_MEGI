# Movio - our company

Movio brings customers, couriers and delivery teams together to manage the delivery journey, from order creation to proof of delivery.

## Pages

- Public pages: `index.html`, `about.html`, `team.html` and `tracking.html`
- Account entry points: `login.html`, `register.html` and `profile.html`
- Client: `client.html`, `client-order.html` and `client-orders.html`
- Courier: `courier.html`, `courier-route.html` and `courier-vehicles.html`
- Staff: `staff.html`, `staff-approvals.html` and `staff-notifications.html`
- Admin: `admin.html` and `admin-users.html`

## Frontend preview

Login and registration use the PHP API, the authentication BLL/DAL and the MySQL/MariaDB `users` table. Passwords are stored as `password_hash()` hashes and verified with `password_verify()`. PHP keeps the authenticated `user_id` and `role` in a server-side session; the session ID is regenerated on sign-in, and the browser's `sessionStorage` only caches display details. Apache rewrites private HTML pages through a PHP session/role check before serving them. Clients are approved immediately; Courier registrations remain pending for Staff review, and Staff applications remain pending for Admin review. Pending and rejected accounts cannot sign in, and existing Staff/Courier sessions are revalidated against the current account role and approval status on each protected request.

To try the account flow, import the schema and seed, sign in with the demo Admin account below, and open **Users and staff** to review Staff applications. Sign in as Staff to review and manage Courier accounts and vehicles in **Courier and vehicle reviews**. Staff can approve or reject pending Couriers, suspend an approved Courier only after any active route is finished, and return a rejected Courier to pending review. Approved vehicles can likewise be suspended only when they are not on an active route; rejected vehicles must return to pending review before they can be approved again. Bikes do not require insurance or inspection documents; all motorized vehicle types require both for registration, approval and route use. Vehicle decisions and their comments are saved in `vehicle_audit`; uploaded documents are stored outside the public web directory. Updating documents returns the vehicle to pending review, while missing, invalid or expired documents block motorized vehicle assignment. The Profile page loads the signed-in account and saves its name, username, phone and optional Portuguese NIF to the database; email and role remain read-only, and the NIF is not copied to browser storage. Submitting `client-order.html` creates an order and its products through the PHP API, then starts the MockGateway checkout. The Client dashboard and **My Orders** load the signed-in Client's orders and latest payment statuses from the database. The Admin dashboard loads order, route and payment summaries; its account counts and pricing are also database-backed. Courier vehicle registration, document updates, route planning, lifecycle actions, e-POD capture and OSRM route maps use the PHP/MySQL backend. Staff notification read markers remain browser-only. If checkout cannot be started, the order remains pending and can be retried from **My Orders**. Private pages are checked by PHP before Apache serves their HTML; client-side checks handle navigation, while APIs independently enforce roles for backend operations.

The public tracking page accepts the sample order references `1042`, `1031` and `1028`. It displays recorded example details only; it does not query live shipments or a backend. Other references return a not-found message.

The project uses the themed `css/style.css`, application styles in `css/cms.css` and the page interactions in `js/main.js` and `js/cms.js`. Courier vehicle details can be edited from **My Vehicles**; changing details or documents returns the vehicle to Staff review. Weight and volume limits are derived from the selected vehicle type. **Completed Orders** in the Courier dashboard shows the authenticated Courier's GPS origin and destination, completion time, products and totals, route, vehicle and any recorded proof; its expandable details reuse the dashboard's Leaflet map. Stored proof images are served by `api/courier/proof.php` only to the Courier who owns the completed order. Client payment checkouts open in a new tab; allow pop-ups for the local Movio site so the checkout's **Close Window** button can close that tab.

## Backend setup (XAMPP)

The backend uses PHP with PDO and MySQL/MariaDB. Start Apache and MySQL in XAMPP, then import `database/schema.sql` followed by `database/seed.sql` using phpMyAdmin. The schema creates the `movio` database.

These two files are the canonical clean-install SQL: the schema includes the payment checkout URL, vehicle-type capacities, delivery proposals, exclusive/general paid-order availability views, and WP4 RTO fields/tables; the seed includes demonstration records for every table. The standard vehicle-type capacities are Bike 45 kg/0.250 m³, Moto 30 kg/0.180 m³, Van 650 kg/3.300 m³ and Truck 3500 kg/20.000 m³ (the Truck value is provisional).

For an existing database, `database/reassignment-migration.sql` adds the capacity-reassignment and proposal-generation fields. Back up the database first and run this one-time migration manually in phpMyAdmin; the application and tests do not execute it automatically.

For Dynamic Dispatch cycles, apply `database/dynamic-dispatch-cycles-migration.sql` after the reassignment migration. It adds persistent cycle state and updates the exclusive/general availability views; existing unassigned paid orders default into the first proposal cycle.

`CREATE TABLE IF NOT EXISTS` does not upgrade tables in an already-created database. For an existing database, first make a verified export/backup. To use the current demo setup, recreate only a disposable local `movio` database and then import the two canonical files. Do not drop a database containing data you need; upgrading a retained database requires a separate, reviewed migration procedure.

When vehicle-type capacities were added, standard types received the values listed above; custom types were backfilled from the minimum capacity of their existing vehicles, or `0` when they had none. This was an existing-database data migration and is not run by the clean-install scripts; preserve or review custom capacities separately when upgrading a database.

`config/database.php` returns a PDO connection and uses these defaults for a local XAMPP installation:

- Host: `127.0.0.1`
- Database: `movio`
- User: `root`
- Password: empty

Set `DB_HOST`, `DB_NAME`, `DB_USER` and `DB_PASS` in the PHP environment to override the local defaults. Do not commit real credentials. Approved seed accounts share this local-demo password:

- Admin: `rita.ferreira@example.test`
- Password: `MovioDemo2026!`

The seed password is public and must only be used with the illustrative local database. Change it or remove the seed accounts before deploying outside the project demonstration.

The seed accounts use fictional names, reserved `.test` email addresses, masked phone numbers and no NIFs. Vehicle registrations and proof-file paths are placeholders, not real documents or identifiers.

Courier access is limited to the Courier's own vehicles, routes and orders already assigned to those routes. Unassigned paid orders are offered individually through the authenticated delivery-proposal workflow; Couriers cannot claim or assign arbitrary orders. Accepted proposals are assigned to a planning Route using the existing vehicle-capacity checks. `POST api/pricing/quote.php` accepts pickup/delivery coordinates and product weights/volumes and returns a quote using the PDF formula: `Fee_base + (OSRM distance in km × Rate_km) + (max(total actual kg, total volume in m³ × 200) × Rate_kg)`. The seed rates match the PDF example; order totals and payment amounts are sample records.

Serve the site through XAMPP Apache (or another PHP server) to use the live quote on `client-order.html`; opening the HTML directly with `file://` cannot call the PHP endpoint. Apache must have `mod_rewrite` enabled and allow `.htaccess` overrides for the private-page session and role check. PHP's cURL extension is required for OSRM routing. Set `OSRM_BASE_URL` to override the default public OSRM endpoint.

### PHP requirements

The backend requires **PHP 8.1 or newer**. Configure these extensions in the PHP runtime used by Apache:

- Required: `pdo_mysql` for MySQL/MariaDB, `curl` for OSRM and MockGateway requests, `fileinfo` and `zlib` for e-POD image validation.
- Recommended: `gd` with JPEG and PNG support. When available, e-POD validation fully decodes supported images and confirms their decoded dimensions. GD is optional: without it, PNGs still undergo chunk, CRC and decompressed-scanline validation, while JPEGs are checked by MIME type, dimensions and file markers but are not fully pixel-decoded.
- Enable PHP `file_uploads`; use `upload_max_filesize=5M` and `post_max_size=12M` for motorized vehicle documents and e-POD uploads.

The project has no Composer or test-framework dependency. Run its database-independent PHP CLI checks from the repository root with:

```powershell
& "C:\xampp\php\php.exe" tests\php-cli.php
```

The checks cover authentication and password hashing, the Client/Courier/Staff registration approval states, Courier licence persistence and Staff review (including account independence, rejection, expiry and Courier-only decisions), vehicle-document privacy and expiry eligibility, weight/volume capacity limits, stable route-stop ordering and pickup-before-delivery, PNG validation, blank-signature rejection and the e-POD upload-size limit. They use SQLite in memory and temporary files only; they do not connect to or alter MySQL. The test runner requires `fileinfo` and `zlib`; it does not require GD.

The MySQL-backed WP3 checks `tests\wp3-proximity-allocation-db.php` and `tests\wp3-delivery-proposals-db.php` require the schema and demo data to be present. They create temporary fixtures in a transaction and roll the database changes back. The proximity test also verifies that a licence-ineligible Courier is excluded from Dispatch and cannot start a route with a Van; the proposal test verifies licence revalidation at acceptance. Run these only against a disposable development database.

Run `& "C:\xampp\php\php.exe" tests\wp3-session-revalidation-db.php` with the local database available to verify that pending/rejected Staff and Courier accounts, and sessions with a stale role, are denied. The test uses a transaction and rolls back its account-state changes.

### WP2 scope and integration status

Implemented WP2 functionality includes vehicle-type capacity checks, approved-vehicle selection, route-pooling service logic, OSRM multi-stop maps, transactional route and order transitions, persisted photo/signature e-POD, completed-delivery history and a reusable backend lookup for a Courier's latest completed delivery across routes. Courier access to unassigned orders and route-pooling assignments is disabled; the route-pooling service is not exposed as a Courier API. The latest-delivery lookup is an internal BLL/DAL operation, not a public endpoint; it returns no data when there is no completed delivery.

Mutating route/order operations require an approved Courier and an approved, owned vehicle where applicable. Protected pages and APIs revalidate the session's current role and approval status; if a Courier becomes unapproved, the existing session can no longer read or mutate Courier data. The operational policy for resolving that Courier's active route remains intentionally unspecified; this implementation does not invent a reassignment or completion path.

WP3 delivery-proposal selection, dispatch, Courier authorization, route assignment after acceptance and the Courier dashboard proposal interface are implemented. Couriers receive eligible paid orders as proposals and cannot claim arbitrary unassigned orders. WP4 re-weighing and Return-to-Origin (RTO) are implemented (see **WP4 Re-weighing, RTO, analytics and CSV** below): an order on `rto_hold` blocks route progress and a `returned` order does not block route completion. If a real weight exceeds individual or remaining route capacity, the order is held for reassignment; after any extra fee is confirmed, its Courier can release it only after confirming the parcel remains at the original pickup. Dispatch then offers the order in a new assignment generation using its saved measured weight, without charging the Client or weighing again. Unresolved cancellations still conservatively block normal route completion.

### Driving licence and vehicle compatibility

Motorized vehicle eligibility is determined by the Courier's registered licence: Moto requires an approved, unexpired category A licence, Van requires category B, and Truck requires category C. A Bike does not require a licence. The same server-side rule is applied when registering or changing a vehicle type, assigning orders to a route, starting a route and selecting or accepting a Dispatch proposal. Vehicles that are no longer eligible remain listed and are not automatically deleted or unapproved.

If a licence expires or loses approval while a route is active, the route and its existing deliveries are not automatically cancelled or interrupted. The current route workflow remains available to finish it; the ineligible motorized vehicle is excluded from new assignments and cannot start another route. Operational handling beyond that existing flow (for example pausing or reassigning an active route) remains for a later policy decision.

## Multi-stop Courier route maps

`GET api/courier/route-map.php?route_id=123` returns the road itinerary and persisted progress for a route owned by the authenticated Courier. The API reads each associated order's pickup and delivery coordinates and status directly from `orders`, builds the deterministic stop sequence in the BLL, and requests a complete GeoJSON route from the existing `OsrmRouteDistance` service. It does not change route or order states. Invalid IDs return `422`, a missing or other-Courier route returns `404`, and OSRM errors/timeouts return `502`.

The response includes the route ID and status, assigned vehicle and capacity from `vehicle_types`, associated order statuses, ordered stops and each stop's persisted state (`pending`, `awaiting_pickup`, `completed` or `cancelled`), the next stop, progress totals, OSRM GeoJSON geometry, road distance in kilometres and estimated duration in seconds. A response for a route containing two orders has this shape:

```json
{
  "route_id": 123,
  "status": "planning",
  "vehicle": {
    "vehicle_id": 12,
    "model": "Mercedes Sprinter",
    "license_plate": "AA-00-AA",
    "approval_status": "approved",
    "type_name": "Van",
    "max_weight_kg": "650.000",
    "max_vol_m3": "3.300"
  },
  "orders": [
    {"order_id": 1043, "status": "initiated"},
    {"order_id": 1044, "status": "initiated"}
  ],
  "stops": [
    {"sequence": 1, "order_id": 1043, "type": "pickup", "latitude": 41.15, "longitude": -8.61},
    {"sequence": 2, "order_id": 1044, "type": "pickup", "latitude": 41.16, "longitude": -8.62},
    {"sequence": 3, "order_id": 1043, "type": "delivery", "latitude": 41.17, "longitude": -8.63},
    {"sequence": 4, "order_id": 1044, "type": "delivery", "latitude": 41.18, "longitude": -8.64}
  ],
  "geometry": {
    "type": "LineString",
    "coordinates": [
      [-8.61, 41.15],
      [-8.62, 41.16],
      [-8.63, 41.17],
      [-8.64, 41.18]
    ]
  },
  "distance_km": 2.84,
  "duration_seconds": 420
}
```

Stop ordering is deterministic: orders are initially sorted by `order_id`, and the pickup of the first order is the starting stop because the system has no live Courier location. At every later step, the service chooses the geographically nearest eligible stop using great-circle distance. A pickup is eligible until collected; a delivery becomes eligible only after its own pickup. Ties follow the order-ID iteration order. During route execution the route's membership and coordinates are not editable, so this same deterministic sequence reconstructs progress after refresh without persisting an extra stop table. The service reports persisted order states against that fixed sequence and does not recalculate it from completion state. This simple nearest-neighbour heuristic is not an optimal vehicle-routing solution and optimizes straight-line proximity, not road travel time; OSRM calculates the final road geometry, distance and duration through the resulting sequence.

Both `courier.html` and `courier-route.html` use the same Leaflet renderer. It draws OSRM's GeoJSON, numbers the stops, uses green pickup and red delivery markers, and fits the map to the route. State-only updates refresh stop labels in place and preserve cached geometry, map position and zoom; itinerary requests are made only when route membership changes. Stale asynchronous responses are ignored. When no route or no assigned orders exist, it shows an empty map/message. An OSRM error is shown to the Courier and never replaced with a straight-line route. The Active Route page offers persisted pickup, e-POD-backed delivery completion and route-finish actions.

To test in the browser, sign in as an approved Courier with an approved vehicle and an existing assigned route. The dashboard should show only that Courier's route data; the unassigned dispatch queue should be unavailable. The Active Route page should show the same itinerary and real route/vehicle/order data. Confirm the request in DevTools **Network** as `GET api/courier/route-map.php?route_id=...`; its `geometry.coordinates` use `[longitude, latitude]` as GeoJSON requires, while stop objects use separate `latitude` and `longitude` values.

In phpMyAdmin, use the actual route ID shown by the dashboard to confirm that the endpoint's stops come from orders associated with that route:

```sql
SELECT route.route_id, route.status, assigned.order_id, assigned.status AS order_status,
       assigned.origin_lat, assigned.origin_long, assigned.dest_lat, assigned.dest_long
FROM routes AS route
LEFT JOIN orders AS assigned ON assigned.route_id = route.route_id
WHERE route.route_id = 123 AND route.courier_id = 3
ORDER BY assigned.order_id;
```

Replace `123` and `3` with the route and Courier IDs in your local database. This query is read-only; there is no migration or schema update for this feature.

To verify authorization, sign in with another Courier and request the first Courier's `route_id`; the endpoint should return `404`. As a Courier, `POST api/courier/orders.php` with `action: "assign_pool"` should return `403` without changing the database. To verify OSRM failure handling, temporarily set `OSRM_BASE_URL` in the local Apache environment to an unavailable local URL such as `http://127.0.0.1:9`, restart Apache, and reload the map. The endpoint should return `502`, the page should display an itinerary error without a route line, and the route/orders should remain unchanged. Restore the normal environment setting and restart Apache afterward.

The existing `GET api/pricing/quote.php` and `OsrmRouteDistance::distanceKm()` contract are preserved: pricing still requests a two-coordinate distance-only route and uses the existing `OSRM_BASE_URL` setting. No schema change or local OSRM installation is required. OSRM is an external dependency; availability, response time and provider waypoint limits can affect routes with many stops. Route coordinates are sent to the configured OSRM host, so the public default has a location-privacy implication; use only with suitable demonstration/test data or an approved `OSRM_BASE_URL`.

`POST api/auth/login.php` authenticates by email/password through `src/BLL/AuthService.php` and `src/DAL/AuthRepository.php`, then sets the PHP session fields `user_id` and `role` from the database record. It rejects every account whose `users.approved_status` is not `approved`. API authorization uses `movioRequireAuthenticated()` and `movioRequireRole()` from `api/bootstrap.php`; resource queries use the session user ID to scope Client and Courier records. `POST api/auth/register.php` hashes and stores passwords and assigns approval by role: Client is immediately approved, Courier is pending Staff review, and Staff is pending Admin review. Admin decisions for Staff use `GET`/`PUT api/admin/users.php`; Staff decisions for Courier accounts use `GET`/`PUT api/staff/courier-applications.php`. The Staff endpoint supports pending applications, suspension of approved accounts without an active route, and moving rejected accounts back to pending review; it does not allow direct re-approval of rejected accounts. `GET api/auth/session.php` restores the current session and `POST api/auth/logout.php` ends it. Signed-in users load and update their own editable profile fields with `GET`/`PUT api/auth/profile.php`; the endpoint does not accept email or role changes.

The Admin pricing form uses `GET`/`PUT api/admin/pricing.php`, and the dashboard summary uses `GET api/admin/dashboard.php`; both require the PHP session role `admin`. Client order creation (`POST api/orders/create.php`), order history (`GET api/orders/mine.php`) and payment endpoints use the same session contract with role `client`.

#### MockGateway test gateway

The payment client uses MockGateway's generic gateway API: `POST /api/base/{slug}/init` and `GET /api/base/{slug}/verify/{payment_id}`. Create a custom gateway from scratch rather than a provider template, whose API paths and request formats differ. The [MockGateway creation guide](https://mockgateway.com/guide/create-payment-gateway) describes the setup; its **Integration** tab provides the gateway slug, test API key and base URL.

Configure the gateway currency as `EUR` and its request fields as follows:

- `amount`: numeric value that accepts decimals
- `currency`: string with three characters
- `order_ref`: string
- `success_redirect`: URL

Map `amount` as the gateway's amount field and `success_redirect` as its return URL field. Use these response templates so they match the PHP client:

Init response:

```json
{
  "txn_id": "{{payment_id}}",
  "txn_status": "{{status}}",
  "payment_url": "{{payment_url}}",
  "amount_charged": "{{amount}}",
  "currency": "{{currency}}"
}
```

Verify response:

```json
{
  "txn_id": "{{payment_id}}",
  "txn_status": "{{status}}",
  "amount_charged": "{{amount}}",
  "currency": "{{currency}}"
}
```

Set `MOCKGATEWAY_SLUG`, `MOCKGATEWAY_API_KEY` and `APP_BASE_URL` in the PHP environment used by Apache. For the XAMPP junction setup, `APP_BASE_URL` should be `http://127.0.0.1/movio`. The default API base is `https://mockgateway.com/api/base`; set `MOCKGATEWAY_BASE_URL` only if MockGateway gives you a different base URL. For XAMPP, keep these `SetEnv` values in local Apache configuration outside the repository. Never commit the API key or send it in chat.

In the gateway builder, use `http://127.0.0.1/movio/client-orders.html` as the required default redirect fallback. In **Field Mapping**, map `amount` as the amount field and `success_redirect` as the redirect URL field; the per-payment URL sent by Movio then points to `api/payments/return.php?movio_payment_id=...`, where the transaction is verified before the database is updated. The return reports the persisted payment status, and dispatch or RTO resolution runs only for the first successful transition from pending to confirmed. When the checkout tab closes, Movio also verifies the transaction through this endpoint and refreshes the order list, including when the gateway only closes the window. On opening My Orders, any payments still marked pending are also re-verified. Configure the mapping during gateway creation; the existing gateway's **Settings** page only exposes its default redirect and webhook settings. Test the hosted checkout with the success, failed and canceled outcomes. Payment start/return endpoints are `POST api/payments/start.php` and `GET api/payments/return.php`.

MockGateway gateways and their transactions belong to the account that created them; GitHub access does not grant MockGateway access. Shared workspaces are not currently available, and sharing an account login is the platform's only sharing option, which it discourages. For group work, each teammate and the professor should create their own test gateway using the same schema and response templates above, then set their own local slug and API key. The code and gateway contract are shared in this repository; credentials are not. See the [MockGateway FAQ](https://mockgateway.com/faq).

The retained route-pooling service reads capacity from `vehicles` joined to `vehicle_types`; its assignment operation is not currently exposed to Couriers. The API response keeps `max_weight_kg` and `max_vol_m3` unchanged for frontend compatibility.

## Courier vehicle management

The Courier vehicle pages use database-backed PHP endpoints:

- `GET api/courier/vehicles.php` returns the authenticated Courier's registered vehicles and all `vehicle_types`. Every response includes capacities sourced from `vehicle_types`.
- `POST api/courier/vehicles.php` registers a pending vehicle. JSON fields:
  ```json
  {
    "license_plate": "AA-00-AA",
    "model": "Mercedes Sprinter",
    "type_id": 3,
    "insurance_expiry_date": "2027-12-31",
    "inspection_expiry_date": "2027-12-31"
  }
  ```
  The server validates the plate, model, type, dates and duplicate plate, then fills `vehicles.max_weight_kg` and `vehicles.max_vol_m3` from the selected type for compatibility. Document file upload remains outside this phase; the schema's document filename fields are not populated by simulated uploads.

- `GET api/courier/orders.php` now also returns `approved_vehicles` for the authenticated Courier.
- Courier requests to assign unassigned orders are rejected; only already assigned route orders are returned to the Courier.
- `POST api/courier/orders.php` also accepts `{ "action": "set_route_vehicle", "route_id": 123, "vehicle_id": 456 }` to change the vehicle of a planning route transactionally. Active routes cannot change vehicles.

The browser can be tested in XAMPP after signing in with an approved Courier account. Open **My Vehicles** to register and list vehicles, and use **Dashboard** to manage the Courier's own route and assigned deliveries. Staff vehicle approval remains a separate WP3 responsibility and is not implemented here.

## Courier access to dispatch-managed orders

`GET api/courier/orders.php` preserves the `orders` response property as an empty list because unassigned dispatch orders are not available to Couriers. It returns the authenticated Courier's own active/planning route orders, vehicles and completed history separately.

Any Courier `POST` that attempts to claim unassigned orders (`assign_pool`, `order_id` or `order_ids`) returns HTTP 403 before starting a transaction. The page keeps its existing layout and explains that assignment is managed by dispatch. `set_route_vehicle` and `remove_route_order` remain limited to the authenticated Courier's own planning route; route lifecycle and map services likewise verify ownership.

The Courier dashboard displays only proposals addressed to the signed-in Courier. A paid order is proposed to the nearest eligible Courier; rejection or expiry advances to the next eligible Courier, and acceptance creates or reuses a planning Route and assigns the order atomically. Removing an order from an owned planning route still changes it back to `pending` and clears `route_id`; it remains available for a later dispatch attempt.

The same authenticated `GET api/courier/orders.php` response includes `completed_orders`, a history of that Courier's completed deliveries across past routes, ordered by `completed_at` descending. Each entry contains the destination coordinates, completion time, product count and product details, plus the e-POD type when recorded; private e-POD file paths are never returned. This history is independent of whether the Courier currently has an open route.

To test pooling in isolation, do not change the seeded route state permanently. Use a disposable Courier or duplicate the local `movio` database before the test. As the `tiago.costa@example.test` account is seeded with an active route, first update only in a disposable test database:

```sql
UPDATE routes
SET status = 'completed'
WHERE courier_id = 3 AND status = 'active';
```

Then create or keep a planning route and confirm that candidate orders have confirmed payments and `route_id IS NULL`. Check results with:

```sql
SELECT route_id, courier_id, vehicle_id, status
FROM routes
WHERE courier_id = 3;

SELECT order_id, route_id, status
FROM orders
WHERE order_id IN (1043, 1044, 1045);

SELECT order_id, status
FROM payments
WHERE order_id IN (1043, 1044, 1045);
```

## Courier route lifecycle and persisted progress

The route/order state transitions use the existing schema; this feature does not run or require a migration:

- Routes: `planning → active → completed`. Starting locks route membership and vehicle selection.
- Orders: accepting a delivery proposal assigns an eligible paid order to a planning Route; removing an order from the Courier's own planning route changes it back to `pending`. Couriers cannot claim unassigned orders manually. Confirming pickup changes `initiated → in_progress`; delivery changes `in_progress → completed` only with a valid stored e-POD. `rto_hold` blocks route progress until its incident is resolved, `returned` orders count as resolved without e-POD, and unresolved `cancelled` orders block normal route completion.
- Every order transition inserts a row into `order_status_log` in the same transaction, attributed to the authenticated Courier. A successful delivery also sets `orders.completed_at` in that transaction.

`GET api/courier/route-map.php?route_id=123` provides the OSRM itinerary plus stop state, next stop, progress totals, `progress.can_finish` and the last completed delivery location/time for future WP3 dispatch use. `GET api/courier/route-lifecycle.php?route_id=123` returns the same persisted progress without calling OSRM, so the Courier can still progress the route if the map provider is unavailable. Stop sequence is the existing deterministic nearest-neighbour sequence from immutable route membership/coordinates. The route and order states are read from MySQL on every changed composition/state signature; browser storage is not used as a source of truth.

The progress-only GET response has this shape (the map endpoint additionally returns `geometry`, `distance_km` and `duration_seconds`):

```json
{
  "route_id": 123,
  "status": "active",
  "vehicle": {
    "vehicle_id": 12,
    "model": "Mercedes Sprinter",
    "license_plate": "AA-00-AA",
    "approval_status": "approved",
    "type_name": "Van",
    "max_weight_kg": "650.000",
    "max_vol_m3": "3.300"
  },
  "orders": [
    {"order_id": 1043, "status": "in_progress", "completed_at": null, "proof_valid": false}
  ],
  "stops": [
    {"sequence": 1, "order_id": 1043, "type": "pickup", "latitude": 41.15, "longitude": -8.61, "status": "completed", "is_next": false},
    {"sequence": 2, "order_id": 1043, "type": "delivery", "latitude": 41.17, "longitude": -8.63, "status": "pending", "is_next": true}
  ],
  "last_completed_delivery": null,
  "progress": {
    "completed_stops": 1,
    "total_stops": 2,
    "next_stop": {"sequence": 2, "order_id": 1043, "type": "delivery", "latitude": 41.17, "longitude": -8.63, "status": "pending", "is_next": true},
    "can_finish": false
  }
}
```

Lifecycle changes use `POST api/courier/route-lifecycle.php` with one of these complete JSON payloads:

```json
{"action":"start_route","route_id":123}
```

Starting is accepted only for an owned `planning` route with one or more `initiated` orders, an approved Courier and route vehicle, confirmed payments with no pending payment attempt, capacity within `vehicle_types`, and no other active route. The operation changes only the route status to `active`.

```json
{"action":"confirm_pickup","route_id":123,"order_id":1043}
```

Pickup is accepted only for the next pickup stop of an active owned route when the order is still `initiated`, payment is confirmed with no pending attempt, and current persisted product weight/volume remains within vehicle capacity. It changes the order to `in_progress` and logs the transition.

```json
{"action":"prepare_delivery_completion","route_id":123,"order_id":1043}
```

This validation-only action requires the next delivery stop and an `in_progress` order. Its response is `{ "route_id": 123, "order_id": 1043, "status": "in_progress", "can_complete": false, "blockers": ["A valid photo or signature e-POD is required."] }` when proof is absent. It does not create proof or change state.

```json
{"action":"complete_delivery","route_id":123,"order_id":1043}
```

The delivery operation repeats the checks under transaction/row locks and requires a real image in the configured private e-POD store and a matching `epods` row. It also requires confirmed payment and no pending payment attempt. The Active Route page uses the single multipart endpoint documented below to save the proof and complete the order atomically. This JSON action cannot create proof; illustrative seed paths that do not resolve to a validated private image are rejected.

```json
{"action":"finish_route","route_id":123}
```

Route finish is accepted only when every routed order is `completed`, each has a valid e-POD, payments have no pending attempt, and there are no cancelled/unresolved orders. It retains all `route_id` associations and logs; the Courier dashboard then reflects zero open routes and can accept a new planning route.

Lifecycle payload validation errors return `422`, an unknown/other-Courier route or an order not on that route returns `404`, invalid state transitions and unmet business rules return `409`, and unexpected database failures return `500`. The authenticated session provides the Courier ID; client-supplied Courier IDs are never accepted.

Transactions serialize route lifecycle operations on the Courier's user row, then lock the owned route, its orders, relevant payment rows, products and e-POD rows. Conditional status updates and status-log inserts commit together. This prevents duplicate pickup/completion logs, simultaneous incompatible transitions, and two routes starting concurrently through these endpoints. Existing route-pooling operations also lock the Courier row before assignment; vehicle change/removal operations lock the planning route and reject non-planning routes.

### Browser and phpMyAdmin test procedure

The seed includes active demo routes for both approved Couriers. Do not mark those routes or orders completed to create a successful demo: that would invent delivery history. Use a disposable copy of the database and create a real test order through the Client workflow, complete its payment through the configured MockGateway, and use an approved Courier/vehicle without another active route. Assign it from the Courier Dashboard, verify `Start route` becomes available, and start it. The Active Route page should show the same route ID, vehicle, stop order, pending pickup and progress after a refresh. Confirm pickup and refresh; the order should be `in_progress`, the pickup stop completed, and the next delivery stop selected.

Use a disposable database for a successful delivery test and submit real test proof through the photo or signature controls documented below. Try `finish_route` early and verify it is rejected. Test unauthorized access with a second Courier and try an order ID outside the active route; both must be rejected. Browser success messages should only follow a successful API response.

In phpMyAdmin, replace route/order/Courier IDs with the values from the disposable test database and verify the backend effects with read-only queries:

```sql
SELECT route_id, courier_id, vehicle_id, status
FROM routes
WHERE route_id = 123;

SELECT order_id, route_id, status, completed_at
FROM orders
WHERE route_id = 123
ORDER BY order_id;

SELECT log_id, order_id, changed_by_user_id, status_name, changed_at
FROM order_status_log
WHERE order_id = 1043
ORDER BY log_id;

SELECT epod_id, order_id, proof_type, file_path, submitted_at
FROM epods
WHERE order_id = 1043;
```

WP3 proposals are stored in `delivery_proposals`; WP4 RTO/re-weighting is integrated into this lifecycle: `rto_hold` blocks pickup, delivery and the next stop; `returned` orders count as resolved for route finish and need no e-POD. Unresolved `cancelled` orders conservatively block progress/finish; pending payment attempts block pickup, completion and route finish. No route-stop table or schema change is necessary for the current model; if later work permits active membership/coordinates to change, introduce a versioned persisted stop sequence with a backfill from each route's existing orders before enabling such changes.

## Electronic proof of delivery (e-POD)

The existing `epods` table is reused without a schema migration. Its unique key on `order_id` allows one proof per order. `file_path` contains only a server-generated filename; the image itself is stored outside the public web root and is never exposed through a direct URL.

Configure a private storage directory for Apache. The default XAMPP location, used when no environment variable is set, is `C:\xampp\private\movio-epods`. To choose another absolute path, add this to the local Apache configuration (for example `C:\xampp\apache\conf\httpd.conf` or a local virtual host), then restart Apache:

```apache
SetEnv EPOD_STORAGE_DIR "C:/xampp/private/movio-epods"
```

Keep the directory outside `htdocs`; the API rejects a configured directory inside `DOCUMENT_ROOT`. Grant the Apache service identity read/write/modify access to the private directory and limit access for other Windows accounts. On Linux, create the directory with restrictive permissions (the application requests mode `0700` for a new directory and `0600` for stored files). Enable PHP `file_uploads`, `fileinfo`, `zlib` and `pdo_mysql`; set `upload_max_filesize=5M` and `post_max_size=12M` in the PHP configuration used by Apache, then restart it. The application rejects empty files, files above 5 MB, images wider/taller than 4096 pixels or above 8 megapixels, mismatched MIME/image formats, and unsupported proof types. Photos accept JPEG or PNG; signatures accept PNG only. Signature PNG data is decoded and must contain enough visible non-white strokes to distinguish it from a blank canvas. This content check does not verify the recipient's identity or the legal authenticity of a signature.

## Driving licence registration

Courier registration now asks whether the applicant has a driving licence. Selecting **No** creates the ordinary pending Courier application without a licence row and does not reject the application. Selecting **Yes** requires a licence number, at least one supported category and a non-expired expiry date. The account, pending licence and categories are inserted in one database transaction. No driving licence document is collected or stored. Staff review declared licence information separately from the Courier account and can approve or reject a pending licence; an expired licence cannot be approved. The licence decision does not change account approval. Vehicle-category compatibility is enforced as described above.

Driving licences use `driving_licences` (one optional row per Courier) and `driving_licence_categories` (one row per selected category). For an existing database, back it up and execute the table SQL for these tables from `database/schema.sql` in phpMyAdmin; importing the whole schema does not update existing tables. If the previous version of this feature was already applied, remove its now-unused column with `ALTER TABLE driving_licences DROP COLUMN document_path;`. The seed uses clearly fictional licence numbers: Courier 3 has approved category B for the Van, and Courier 6 has approved categories A and A1 for the Moto. It also includes pending, rejected and expired examples; Courier 11 remains without a licence and has a bicycle. The Staff licence table lists all Couriers, including already-approved accounts and accounts without a licence, so licence decisions remain independent of account decisions.

The Staff-only `GET` and `PUT api/staff/driving-licences.php` endpoint lists these declared details and saves `approved` or `rejected` decisions for pending licences. Approval of an expired licence is rejected by the server; neither decision changes `users.approved_status`. This stage does not verify licence documents.

Approved Couriers can add or update their own licence from **My profile** through `GET` and `PUT api/courier/driving-licence.php`. A new or changed submission returns to `pending`; submitting unchanged details preserves the current approval. Updates are transactional, reject expired dates, and are blocked while that Courier has an active route. The Staff licence list includes updated submissions, and the vehicle eligibility service reads the current approval and categories on every request, so a later Staff approval restores compatible vehicle eligibility without changing vehicle records.

## Vehicle document review

The existing `vehicles.insurance_expiry_date`, `inspection_expiry_date`, document-reference fields and `documents_updated_at` are reused, along with `vehicle_audit`; no schema migration is required. Bikes are exempt from insurance and inspection documents. Every motorized vehicle requires both documents for registration, Staff approval, assignment and route start. Uploads accept PDF, JPEG or PNG files up to 5 MB each. The default private XAMPP storage directory is `C:\xampp\private\movio-vehicle-documents`; optionally configure an absolute path outside `htdocs` with `SetEnv VEHICLE_DOCUMENTS_DIR "C:/xampp/private/movio-vehicle-documents"`. Staff can download submitted documents through the role-protected API. Replacing a document resets the vehicle's approval to pending. Set `upload_max_filesize=5M` and `post_max_size=12M` to support both motorized vehicle documents in one request.

PNG validation checks chunk CRCs, decompressed scanline length and filter bytes. When GD is installed and supports the uploaded format, the validator also decodes the complete image and confirms its dimensions. GD is recommended for every development and deployment environment but is not made mandatory by this project. Without GD, JPEG validation checks Fileinfo MIME, dimensions and SOI/EOI markers rather than fully decoding JPEG pixels; consider requiring a decoder for a high-assurance production deployment.

The authenticated Courier endpoint is `POST api/courier/epod.php` with `multipart/form-data`:

| Field | Value |
| --- | --- |
| `order_id` | Positive order ID assigned to the Courier's active route |
| `proof_type` | `photo` or `signature` |
| `proof_file` | A JPEG/PNG photo, or a PNG exported from the signature Canvas |

Example request (replace the file and endpoint with a real test delivery in a disposable database; the session cookie must belong to the approved Courier):

```sh
curl -b cookies.txt \
  -F "order_id=1043" \
  -F "proof_type=photo" \
  -F "proof_file=@C:/test-data/actual-delivery.jpg;type=image/jpeg" \
  http://127.0.0.1/movio/api/courier/epod.php
```

Canvas signatures are sent as PNG:

```sh
curl -b cookies.txt \
  -F "order_id=1043" \
  -F "proof_type=signature" \
  -F "proof_file=@C:/test-data/recipient-signature.png;type=image/png" \
  http://127.0.0.1/movio/api/courier/epod.php
```

Success response:

```json
{
  "route_id": 123,
  "order_id": 1043,
  "status": "completed",
  "proof_type": "photo"
}
```

The service confirms the authenticated Courier is approved, owns the active route, and is at that order's next delivery stop; it also locks and validates the `in_progress` order and its confirmed payment. A valid proof is stored under a random server-generated filename, inserted into `epods`, and the order is changed to `completed` with `completed_at` and an `order_status_log` row. All database operations commit together. The existing JSON `complete_delivery` action cannot bypass proof validation: it also verifies that an existing e-POD row points to a valid image under the configured private directory. Illustrative seed paths such as `demo/order-1041-proof.jpg` are not accepted as proof.

The filesystem and MySQL cannot share a transaction. The endpoint stores the image while the PDO transaction is open; if an insert, state/log update, or commit fails, it rolls back and deletes the newly written file. A failed cleanup is logged and can leave an orphaned private file, but cannot create a completed order or expose the image publicly. Submissions for an order that already has an e-POD are rejected and never replace the previous file. Unexpected server errors are logged with their processing stage and database error code to `epod-errors.log` in the private storage directory; the client receives only a generic error. If that directory is unavailable, the endpoint falls back to the Apache SAPI error log.

### Browser and database test procedure

1. Use a disposable copy of the database; do not complete seeded deliveries or treat seed e-POD paths as real evidence.
2. Sign in as an approved Courier and use a test order that has been paid, assigned to the active route, and picked up. The next stop must be that order's delivery.
3. For a photo, select/capture a JPEG or PNG, confirm its preview, then try **Remove photo** and select it again. **Confirm delivery** stays disabled without an eligible file.
4. For a signature, draw with a mouse or touch, test **Clear signature**, draw again, and confirm. An empty Canvas is rejected by both the page and server.
5. In DevTools Network, confirm one multipart `POST api/courier/epod.php`, a success response, and then the refreshed progress. The map composition and OSRM itinerary are reused when its route/order membership has not changed.
6. In phpMyAdmin, verify the real records with read-only queries:

```sql
SELECT epod_id, order_id, proof_type, file_path, submitted_at
FROM epods
WHERE order_id = 1043;

SELECT order_id, route_id, status, completed_at
FROM orders
WHERE order_id = 1043;

SELECT log_id, order_id, changed_by_user_id, status_name, changed_at
FROM order_status_log
WHERE order_id = 1043
ORDER BY log_id;

SELECT route_id, courier_id, status
FROM routes
WHERE route_id = 123;
```

Check that `file_path` is a generated filename rather than an absolute path, and that the same filename exists only in the private storage directory. Use invalid MIME data, a blank signature, an oversized image, an order owned by another Courier, an out-of-sequence delivery, and a duplicate upload to verify errors do not change the order status or add a second history entry. After all orders have valid proofs, **Finish route** becomes available; finish it and verify the route status is `completed`, all order associations and status history remain, and the Courier dashboard shows the updated counts. Do not manually insert proof rows or perform successful-completion tests against seeded active routes.

WP3 delivery-proposal persistence, Courier authorization, route assignment after acceptance and the Courier dashboard proposal interface are implemented. WP4 re-weighing and Return-to-Origin (RTO) are integrated: `rto_hold` blocks route progress until the Client resolves the incident, and a `returned` order does not block route finish. Capacity-exceeded orders can be released for reassignment after any extra payment is settled and the Courier confirms the original pickup location; reassignment preserves the measured weight and creates a new proposal generation. Unresolved cancellations continue to block normal delivery progression and route finish.

## WP3 delivery proposal workflow

`delivery_proposals` records each proposal's order, Courier, creation time, generated expiry time and state (`pending`, `accepted`, `rejected` or `expired`). It has foreign keys to `orders.order_id` and `users.user_id`; the BLL only creates proposals for approved Couriers and orders with confirmed payment that are still pending and unassigned. Payment and route information are validated from the existing tables and are not duplicated in the proposal row.

The database calculates `expires_at` as exactly 60 seconds after `created_at`. A stored generated pending marker and unique `(order_id, pending_marker)` index allow only one pending proposal for an order while retaining any number of accepted, rejected or expired proposals. The workflow reuses `CourierProximityService::findClosestCourier` and persists proposal cycles separately from assignment generations. Rejection or expiry advances to the next eligible Courier. Once all eligible Couriers have received an offer in a cycle, cycle one waits 30 seconds before cycle two; if both cycles end without acceptance, the order enters the generally available pool. Empty cycles are not counted, and unavailable orders remain pending for later worker retries.

Accept/reject endpoints use the Courier ID from the authenticated session. Acceptance re-locks the order and proposal, checks that the proposal is still pending and unexpired and that the order still has a confirmed payment with no pending attempt, then calls the existing route-pooling assignment rules in the same SQL transaction. It creates or reuses a planning Route, assigns the order (`route_id`, status `initiated`) and changes the proposal to `accepted` atomically. The conditional order update, row locks, generated unique pending key and proposal ownership check prevent concurrent/duplicate assignments.

The relevant endpoints are:

- `GET api/courier/delivery-proposals.php` lists pending proposals for the signed-in Courier.
- `POST api/courier/delivery-proposals.php` accepts `{ "proposal_id": 123, "decision": "accepted" }` or `{ "proposal_id": 123, "decision": "rejected" }`.
- `GET api/payments/return.php` starts dispatch immediately after gateway verification confirms payment.

The Courier dashboard keeps the timed **Delivery proposals** section and adds **Available orders** for the generally available pool. Only exclusive proposals have a 60-second countdown; general orders have no response timer. The dashboard polls the authenticated proposal endpoint every five seconds and refreshes the Courier's route data after acceptance. The backend remains authoritative for expiry, eligibility, capacity and assignment.

To exercise the interface, sign in as an approved Courier with an approved vehicle and open `courier.html`. Make a paid, unassigned test order eligible for dispatch, then use **Reject** and verify a new eligible Courier receives the next proposal. For timeout, leave the page open (or close it while the backend worker is running) until the countdown reaches zero; the old offer should become unavailable and dispatch should advance. After every eligible Courier has received and rejected or expired a proposal in cycle one, verify the worker waits at least 30 seconds before sending cycle-two proposals. Exhaust cycle two and verify the order appears in **Available orders** without a timer; accept it and confirm the first Courier receives it through Route Pool while it disappears for other Couriers. Confirm proposal/order/route states in `delivery_proposals`, `orders` and `routes`; use disposable test data rather than seeded orders.

Run `bin/dispatch-delivery-proposals.php` as a long-running CLI worker. It processes expiry and dispatch retries every 10 seconds, and obtains a MySQL named lock so duplicate worker instances do not run. On Windows, create a Task Scheduler task with an **At startup** trigger and this action:

```text
Program: C:\xampp\php\php.exe
Arguments: C:\xampp\htdocs\movio\bin\dispatch-delivery-proposals.php
```

Use the same database environment variables as Apache when they differ from the XAMPP defaults. For a one-time/manual check, run `C:\xampp\php\php.exe bin\dispatch-delivery-proposals.php --once`.

The canonical `database/schema.sql` defines both `delivery_proposals` and the paid-order view. Confirm the table and constraints with:

```sql
SHOW CREATE TABLE delivery_proposals;
SELECT TABLE_NAME, COLUMN_NAME, CONSTRAINT_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME
FROM information_schema.KEY_COLUMN_USAGE
WHERE TABLE_SCHEMA = 'movio'
  AND TABLE_NAME = 'delivery_proposals'
ORDER BY CONSTRAINT_NAME;
```

The state logic is in `src/BLL/DeliveryProposalService.php` and `src/BLL/DeliveryProposalWorkflowService.php`; prepared PDO statements and row locking are in `src/DAL/DeliveryProposalRepository.php`. Run the database-backed check after importing the canonical schema and seed:

```powershell
& "C:\xampp\php\php.exe" tests\wp3-delivery-proposals-db.php
```

The test creates temporary eligible Couriers, paid orders, vehicle documents and completed-delivery locations inside a transaction. It verifies nearest-Courier selection, Reject, Timeout, late-accept rejection, Accept with Route assignment, no-Courier/capacity behavior, pending-payment exclusion and that proposal history never repeats a Courier. All database rows are rolled back and temporary documents removed.

## WP3 Courier proximity selection

`src/BLL/CourierProximityService.php::findClosestCourier($orderId)` remains the internal nearest-Courier selector used by the proposal workflow. It only considers orders returned by `courier_available_orders` (pending, unassigned and payment-confirmed). A Courier's location is the destination of their most recently completed delivery, ordered by `completed_at` and then `order_id`. Until the first completed delivery, Dispatch uses the approximate starting coordinates saved by that Courier in `profile.html`. The starting location is not live GPS tracking; leaving both fields blank keeps a Courier without delivery history out of proximity dispatch.

The selector filters to approved Courier accounts and uses `CourierVehicleService` to require an approved, licence-eligible vehicle. Motorized vehicles must also have valid, unexpired insurance and inspection documents; Bikes are exempt. It excludes any Courier already contacted for that order and stops when the order already has a pending or accepted proposal. Distances use the shared Haversine/great-circle calculation in `CourierRouteMapService`, in kilometres, with a deterministic Courier-ID tie-break. Results include the selected Courier, distance, location source (`completed_delivery` or `initial`), suitable vehicle and any reusable planning Route.

Route availability and capacity follow the existing `RoutePoolService` rules: an active Route or inconsistent multiple planning Routes makes the Courier unavailable, while a single planning Route remains eligible if its existing load plus the new order fits an approved vehicle. This preserves Route pooling without bypassing the existing assignment checks.

For an existing `movio` database, `CREATE TABLE IF NOT EXISTS` in `database/schema.sql` does not add the new nullable fields to an already-created `users` table. Run this once in phpMyAdmin before using the profile or Dispatch changes; it preserves existing rows:

```sql
ALTER TABLE users
    ADD COLUMN initial_latitude DECIMAL(9, 6) NULL,
    ADD COLUMN initial_longitude DECIMAL(9, 6) NULL,
    ADD CONSTRAINT chk_users_initial_location_pair CHECK (
        (initial_latitude IS NULL AND initial_longitude IS NULL)
        OR (initial_latitude IS NOT NULL AND initial_longitude IS NOT NULL)
    ),
    ADD CONSTRAINT chk_users_initial_latitude CHECK (
        initial_latitude IS NULL OR initial_latitude BETWEEN -90 AND 90
    ),
    ADD CONSTRAINT chk_users_initial_longitude CHECK (
        initial_longitude IS NULL OR initial_longitude BETWEEN -180 AND 180
    );
```

Couriers can set or clear both values in their profile. The application validates that both coordinates are supplied together and fall within valid latitude/longitude ranges; seed data intentionally does not invent a starting location.

Run the database-backed integration test from the repository root:

```powershell
& "C:\xampp\php\php.exe" tests\wp3-proximity-allocation-db.php
```

It uses a paid/unassigned order and existing account/history records, inserts temporary Courier, vehicle, Route, order, product and proposal fixtures inside a transaction, and rolls back all database rows. It creates valid PDF documents in a temporary private directory and removes them afterward. The test checks three distinct delivery locations, initial-location fallback and precedence, the nearest selection, invalid documents, pending/unapproved Couriers, missing locations, proposal history, payment eligibility, planning-route pooling, capacity and active-route handling. The Courier page shows pending proposals and provides Accept/Reject actions; the order queue itself remains unavailable for manual Courier assignment.

## WP4 Re-weighing, RTO, analytics and CSV

WP4 adds the Courier re-weighing and Return to Origin (RTO) workflow, the Admin analytics dashboard, the public KPIs and CSV import/export. All database access uses prepared PDO statements in `src/DAL`; the rules are in `src/BLL`.

### Database changes and demo data

WP4 changes are part of the canonical scripts: `database/schema.sql` defines the `rto_hold` and `returned` order states, `orders.actual_weight_kg` and `orders.weighed_at`, the `rto_incidents` table and `payments.rto_incident_id`; `database/seed.sql` adds the WP4 demo data. Existing databases do not receive new columns automatically; follow the backup and upgrade guidance in **Backend setup (XAMPP)**.

Demo data: order 1042 (Client `mariana.silva@example.test`, Courier `tiago.costa@example.test`) is `in_progress` with 3 kg declared, ready to be weighed live. Order 1046 has a resolved incident (weighed at 8 kg; the volumetric weight still prevails, so only the distance adjustment of 11.10 EUR was charged) and its confirmed extra payment. Order 1047 (Client `ines.cardoso@example.test`, Courier `beatriz.santos@example.test`) is on `rto_hold` waiting for the Client to pay 6.96 EUR.

### Re-weighing and Return to Origin (RTO)

1. On **Active Route** (`courier-route.html`), the **Weigh parcels** panel lists the Courier's `initiated` and `in_progress` orders. The Courier enters the real weight (`POST api/courier/reweigh.php`).
2. If the real weight is not above the declared weight (sum of the order's products), it is recorded and the delivery continues.
3. If it is above, the price is recalculated with the existing `PricingService` (OSRM distance, real weight, declared volume, current Admin rates). The order moves to `rto_hold` and an `rto_incidents` row is created:
   `extra = max(0, recalculated price - price paid) + distance_km x Rate_km`
   While the order is on hold the route lifecycle refuses pickup, delivery and the next stop.
4. In **My Orders** (`client-orders.html`) the Client sees the reason and amounts (`GET api/orders/rto.php`) and can pay the extra fee to continue delivery (`POST api/payments/rto-start.php`). The fee is paid through MockGateway; the payment row has `rto_incident_id` set. If the Client does not pay, the order stays on RTO hold with its assigned Courier, and pickup and delivery remain blocked.
5. When `api/payments/return.php` confirms the payment, the incident is resolved and, in the same transaction, the order returns to its previous state (`initiated` or `in_progress`) so delivery can continue. This also applies to previously created RTO payments whose stored resolution was `return`; existing incident, payment and status-history records are retained.

Each order can be weighed only once. The API rejects subsequent submissions, including after an RTO payment resumes the delivery, so the same weight difference cannot create another incident or extra charge. Only one open incident per order is allowed (`open_marker` with a unique index), and CHECK constraints reject incidents without excess weight or with a zero extra fee.

Test: sign in as Courier `tiago.costa@example.test`, start a route with an `initiated`/`in_progress` order, submit a weight above the declared one, then sign in as the order's Client and pay the extra fee with the MockGateway **Success** outcome.

### Analytics and public KPIs

- `GET api/public/kpis.php` (no sign-in, shown on `index.html`): routes created today, approved Couriers and approved vehicles by type.
- `GET api/admin/analytics.php` (Admin, shown on `admin.html`): confirmed revenue in total and for the last 6 months, average delivery time (order creation to completion), Couriers on active routes, completed orders, approved vehicles by type and the RTO incident rate (orders with an RTO incident / orders assigned to a route).

### Staff access

On **Users and staff** (`admin-users.html`) the Admin can **Revoke access** or **Restore access** of a decided Staff account at any time (`GET`/`PUT api/admin/staff-access.php`). Revoking sets `approved_status = rejected`, so the account can no longer sign in; the account is not deleted because `vehicle_audit` and other history tables reference it. Existing sessions are revalidated against the database on each protected request, so revoked access is denied on the next request.

On **Courier and vehicle reviews** (`staff-approvals.html`), Staff can manage every Courier account and registered vehicle, not only pending applications. An approved Courier or vehicle cannot be suspended while it is assigned to an active route. Rejected Couriers and vehicles can only return to `pending` review, and a vehicle must pass the normal document checks before it can be approved again. Courier decisions update `users.approved_status` and `users.review_comment`; vehicle decisions continue to use `vehicle_audit`. These transitions use the existing schema and do not require a migration.

### CSV import and export

The **Import / export data** panel on `admin.html` uses:

- `GET api/admin/csv-export.php?type=users|staff|vehicles|orders` downloads a UTF-8 CSV. Password hashes and NIFs are never exported; text cells starting with `=`, `+`, `-` or `@` are prefixed with `'` to prevent CSV formula injection. Add `&template=1` to download an import template with one example row.
- `POST api/admin/csv-import.php` (multipart fields `type` and `file`, `.csv`, up to 1 MB / 1000 rows, comma or semicolon separated). Every row is validated (required fields, unique username/email/licence plate in the database and in the file, roles, coordinates, product categories, positive numbers, dates `YYYY-MM-DD`, existing Courier/Client/vehicle type). If any row is invalid nothing is imported and all errors are returned with their line numbers; otherwise all rows are inserted in one transaction.

For imported orders, `category` must exactly match one of these values: `Electronics`, `Food`, `Furniture`, `Clothing`, `Books`, `Documents`, `Home appliances`, `Home`, `Sports`, or `Other`. Keep the spelling and capitalization; use `Clothing` rather than `Clothes`, and `Other` rather than generic labels such as `General`. Invalid categories are reported against their CSV row and prevent the whole file from being imported. Download the orders template with `GET api/admin/csv-export.php?type=orders&template=1`.

Import columns:

| Type | Columns |
|---|---|
| users | `username, email, name, phone, role (client/courier), approved_status, password` |
| staff | `username, email, name, phone, approved_status, password` |
| vehicles | `courier_email, type_name, license_plate, model, insurance_expiry_date, inspection_expiry_date` |
| orders | `client_email, origin_lat, origin_long, dest_lat, dest_long, description, category, weight_kg, volume_m3, total_price` |

Imported passwords are stored only as `password_hash()` hashes. Imported vehicles start as `pending` for Staff review and imported orders start as `pending` and unpaid with one product each. Bike CSV rows may leave both document-expiry fields blank; imported motorized vehicles must have their insurance and inspection files uploaded before Staff can approve them. Admin accounts are never imported.
