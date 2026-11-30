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

Login and registration use the PHP API and the MySQL/MariaDB `users` table. PHP keeps the authenticated `user_id` and `role` in a server-side session; the browser's `sessionStorage` only caches display details. Staff applications are saved with `approved_status = 'pending'`; an Admin can review them in **Users and staff**. Pending and rejected accounts cannot sign in.

To try the account flow, import the schema and seed, sign in with the demo Admin account below, and open **Users and staff** to review Staff applications. The Profile page loads the signed-in account and saves its name, username, phone and optional Portuguese NIF to the database; email and role remain read-only, and the NIF is not copied to browser storage. Submitting `client-order.html` creates an order and its products through the PHP API, then starts the MockGateway checkout. The Client dashboard and **My Orders** load the signed-in Client's orders and latest payment statuses from the database. The Admin dashboard loads order, route and payment summaries; its account counts and pricing are also database-backed. Courier available orders, assignment and summary counts use the database; route progress and proof-of-delivery interactions, vehicle registration, document uploads and Staff workflows remain browser demonstrations. If checkout cannot be started, the order remains pending and can be retried from **My Orders**. Client-side page checks are for navigation only—the PHP APIs enforce roles for backend operations.

The public tracking page accepts the sample order references `1042`, `1031` and `1028`. It displays recorded example details only; it does not query live shipments or a backend. Other references return a not-found message.

The project uses the themed `css/style.css`, application styles in `css/cms.css` and the page interactions in `js/main.js` and `js/cms.js`. Client payment checkouts open in a new tab; allow pop-ups for the local Movio site so the checkout's **Close Window** button can close that tab.

## Backend setup (XAMPP)

The backend uses PHP with PDO and MySQL/MariaDB. Start Apache and MySQL in XAMPP, then import `database/schema.sql` followed by `database/seed.sql` using phpMyAdmin. The schema creates the `movio` database.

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

Courier order listings must use the `courier_available_orders` view (or apply its confirmed-payment condition) so pending or failed payments never expose an order to a courier. `GET api/courier/orders.php` lists eligible orders for the signed-in Courier; `POST` with an `order_id` assigns one transactionally to the Courier's planning route, creating one with the first approved vehicle when needed. Assignment is blocked during an active route and checked against vehicle capacity. `POST api/pricing/quote.php` accepts pickup/delivery coordinates and product weights/volumes and returns a quote using the PDF formula: `Fee_base + (OSRM distance in km × Rate_km) + (max(total actual kg, total volume in m³ × 200) × Rate_kg)`. The seed rates match the PDF example; order totals and payment amounts are sample records.

Serve the site through XAMPP Apache (or another PHP server) to use the live quote on `client-order.html`; opening the HTML directly with `file://` cannot call the PHP endpoint. PHP's cURL extension is required for OSRM routing. Set `OSRM_BASE_URL` to override the default public OSRM endpoint.

`POST api/auth/login.php` authenticates by email/password and sets the PHP session fields `user_id` and `role` from the database record. `POST api/auth/register.php` creates Client/Courier accounts and Staff applications; `GET api/auth/session.php` restores the current session and `POST api/auth/logout.php` ends it. Signed-in users load and update their own editable profile fields with `GET`/`PUT api/auth/profile.php`; the endpoint does not accept email or role changes. New Staff applications must be approved in **Users and staff**. The account list and approvals use `GET`/`PUT api/admin/users.php`, restricted to Admin sessions.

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

In the gateway builder, use `http://127.0.0.1/movio/client-orders.html` as the required default redirect fallback. In **Field Mapping**, map `amount` as the amount field and `success_redirect` as the redirect URL field; the per-payment URL sent by Movio then points to `api/payments/return.php?movio_payment_id=...`, where the transaction is verified before the database is updated. When the checkout tab closes, Movio also verifies the transaction through this endpoint and refreshes the order list, including when the gateway only closes the window. On opening My Orders, any payments still marked pending are also re-verified. Configure the mapping during gateway creation; the existing gateway's **Settings** page only exposes its default redirect and webhook settings. Test the hosted checkout with the success, failed and canceled outcomes. Payment start/return endpoints are `POST api/payments/start.php` and `GET api/payments/return.php`.

MockGateway gateways and their transactions belong to the account that created them; GitHub access does not grant MockGateway access. Shared workspaces are not currently available, and sharing an account login is the platform's only sharing option, which it discourages. For group work, each teammate and the professor should create their own test gateway using the same schema and response templates above, then set their own local slug and API key. The code and gateway contract are shared in this repository; credentials are not. See the [MockGateway FAQ](https://mockgateway.com/faq).

If you imported `database/schema.sql` before the `checkout_url` field was added to payments, run `database/migrations/001_add_payment_checkout_url.sql` once. Fresh installations should import only the current schema and seed files.

## Vehicle-type capacity migration

The route capacity reference is moving from the vehicle-specific `vehicles.max_weight_kg` and `vehicles.max_vol_m3` fields to `vehicle_types.max_weight_kg` and `vehicle_types.max_vol_m3`. The existing fields remain in `vehicles` temporarily for compatibility with other WP1 features.

For an existing database, run `database/migrations/002_add_vehicle_type_capacity.sql` once in phpMyAdmin:

1. Open `http://127.0.0.1/phpmyadmin/`, select the `movio` database and open the **SQL** tab.
2. Open the migration file in a text editor, copy its complete contents and paste them into the SQL box.
3. Confirm that the statement starts with `USE movio;` and select **Execute**.
4. Check the migration with:
   ```sql
   SELECT type_name, max_weight_kg, max_vol_m3
   FROM vehicle_types
   ORDER BY type_id;
   ```

The migration adds nullable columns first, fills all existing types and only then applies `NOT NULL` and non-negative `CHECK` constraints. It does not recreate tables or remove orders, payments, routes or other existing records. It also preserves custom or additional vehicle types by deriving fallback values from vehicles of that type. The standard values are Bike 45 kg/0.250 m³, Moto 30 kg/0.180 m³, Van 650 kg/3.300 m³ and Truck 3500 kg/20.000 m³. The Truck value is provisional and can be confirmed by the group later.

Fresh installations should import the updated `database/schema.sql` followed by `database/seed.sql`; they do not need to run this migration. Courier route assignment now reads capacity from `vehicles` joined to `vehicle_types`, while the API response keeps `max_weight_kg` and `max_vol_m3` unchanged for frontend compatibility.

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
- `POST api/courier/orders.php` accepts `vehicle_id` when assigning an order to a route. If a planning route exists, the selected vehicle must belong to the Courier and be approved.
- `POST api/courier/orders.php` also accepts `{ "action": "set_route_vehicle", "route_id": 123, "vehicle_id": 456 }` to change the vehicle of a planning route transactionally. Active routes cannot change vehicles.

The browser can be tested in XAMPP after signing in with an approved Courier account. Open **My Vehicles** to register and list vehicles, and use **Dashboard** to select an approved vehicle and assign paid orders. Staff vehicle approval remains a separate WP3 responsibility and is not implemented here.

## Route pooling and planning-route management

`POST api/courier/orders.php` supports atomic assignment of several paid orders with this payload:

```json
{
  "action": "assign_pool",
  "order_ids": [1043, 1044, 1045],
  "vehicle_id": 12
}
```

The endpoint validates duplicate and nonexistent identifiers, confirmed payments, pending/unassigned status, Courier ownership and approved status of the vehicle, and open active/planning routes. It creates a `planning` route when necessary or uses the existing planning route. It calculates existing and selected product totals in PHP from `products` and compares them with `vehicle_types` capacity fields. Any eligibility or capacity failure rolls back all route and order changes and returns HTTP 409 or 422.

The existing individual payload remains compatible:

```json
{
  "order_id": 1043,
  "vehicle_id": 12
}
```

An order can be removed from a planning route with:

```json
{
  "action": "remove_route_order",
  "route_id": 123,
  "order_id": 1043
}
```

Removal is transactional, changes the order back to `pending`, clears `route_id`, and records `pending` in `order_status_log`. Removal is rejected for active/completed routes.

The Courier dashboard's Available paid orders section supports checkboxes, cumulative selection totals, vehicle remaining capacity and a batch assignment button. Its Route in preparation and Route preview orders areas are refreshed from `GET api/courier/orders.php`; they use real route, vehicle and order identifiers and no longer depend on browser route preview data for route membership.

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
