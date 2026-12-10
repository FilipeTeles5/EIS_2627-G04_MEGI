# Movio — Courier Management System

Movio is a web-based delivery management system developed for Enterprise Information Systems (EIS), Master's in Industrial Engineering and Management, FEUP, academic year 2026/2027. It connects customers, couriers and delivery teams, from order creation and payment to route planning, delivery and proof of delivery.

**Group:** EIS_2627-G04_MEGI  
**Team:** Carlos Silva, Carolina Coutinho, Filipe Teles and João Amorim.

## 1. Architecture and technologies

Movio follows a three-tier architecture:

| Layer | Technologies and responsibilities |
|---|---|
| Presentation | HTML5, CSS, Bootstrap, JavaScript and Leaflet/OpenStreetMap; communicates with PHP REST endpoints. |
| Business Logic (BLL) | Object-oriented PHP services for authentication, validation, pricing, dispatch, route capacity, delivery lifecycle and RTO. |
| Data Access (DAL) | PDO repositories with prepared SQL statements and a relational MySQL/MariaDB database. |

External services: OSRM for road distances and multi-stop itineraries; MockGateway for simulated payments. PHP sessions provide authentication and role-based authorization; passwords are stored as hashes using `password_hash()` and checked with `password_verify()`. Private application pages are served through an Apache rewrite rule and PHP session check; API endpoints independently validate access and resource ownership.

## 2. Main features

| Role | Features |
|---|---|
| Client | Register and manage a profile, create orders with multiple products, obtain price quotes, pay through MockGateway, consult order history and tracking, and settle RTO charges. |
| Courier | Register vehicles and driving licence details, accept or reject delivery proposals, claim generally available paid orders, pool orders, select an eligible vehicle, plan and execute routes, record actual weight, submit electronic proof of delivery (e-POD) and consult completed deliveries. |
| Staff | Review Courier accounts, driving licences and vehicle documents; approve, reject or suspend eligible accounts and vehicles; consult operational alerts, vehicle audit history and completed orders. |
| Admin | Manage Staff access and applications, consult users and analytics, configure pricing, and import/export CSV data. |

Clients are approved immediately. Courier accounts require Staff approval, and Staff accounts require Admin approval. Driving licence and vehicle approvals are independent of account approval. Pending and rejected accounts cannot sign in. Updating licence information or vehicle documents requires a new review. Approved Couriers and vehicles cannot be suspended while assigned to an active route.

The tracking page displays real persisted order data and status history for the authenticated Client's own orders, rather than live GPS positions. Public homepage KPIs use database-backed data. Staff notification read markers are maintained in the browser.

## 3. Work Packages

### WP1 — Virtual Payment System

Order quotes use OSRM road distance and the following formula:

```text
Chargeable weight = max(total physical weight in kg, total volume in m³ × 200)
Price = base fee + distance in km × rate per km + chargeable weight × rate per kg
```

The initial rates are €2.50, €0.40/km and €0.30/kg. Admin can change these values. Payments are initiated and verified through MockGateway; only confirmed, otherwise eligible paid orders enter Dispatch. Failed or cancelled payment attempts do not authorize a delivery. Clients can retry eligible unpaid orders from My Orders. Additional RTO payments use the same gateway.

### WP2 — Route Pooling & Merging

Couriers can group multiple eligible orders into a planning route. The system checks total weight and volume against the vehicle type's capacity. A route may be modified before it starts; removing an order returns it to Dispatch with a new assignment generation. Active routes cannot change vehicles or membership through normal planning operations.

| Vehicle type | Maximum weight (kg) | Maximum volume (m³) | Required licence category* |
|---|---:|---:|---|
| Bike | 45 | 0.250 | None |
| Moto | 30 | 0.180 | A |
| Van | 650 | 3.300 | B |
| Truck | 3500 | 20.000 | C |

*These capacities and licence-category rules are simplified project conventions, not a legal vehicle classification. Motorized vehicles require valid approved licence information and insurance/inspection documents. Bikes are exempt from these document requirements. Licence numbers accept 4–20 letters, digits or hyphens, including at least one digit; Staff reviews the actual application.

The route planner starts with the pickup closest to the Courier's last completed delivery or initial profile coordinates (when no history exists). It then selects the nearest eligible stop, ensuring every pickup precedes its delivery. If no valid starting location exists, it uses the deterministic original ordering. This nearest-neighbour heuristic is not a globally optimal routing algorithm. OSRM supplies the road geometry, distance and estimated duration; Leaflet displays numbered stops. The sequence remains stable during normal active-route execution.

The Courier confirms pickup and delivery and submits a valid photo **or** canvas signature for e-POD. The database preserves route, order, delivery proof and status history. A route can finish only when its lifecycle conditions are satisfied.

### WP3 — Dynamic Dispatch

The worker selects eligible Couriers using great-circle distance from the last completed delivery or, if none exists, the initial profile coordinates. Eligibility includes account approval, valid licence and documents where required, vehicle capacity and route availability. Couriers on active routes do not receive new assignments; planning routes can receive additional orders if capacity permits.

| Dispatch setting | Value |
|---|---|
| Exclusive offer validity | 60 seconds |
| Maximum exclusive cycles | 2 |
| Delay between cycles | 30 seconds |
| Periodic dispatch retry interval | 10 seconds |
| General availability time limit | None |

Rejection or expiry advances to another eligible Courier. After the first exhausted cycle, the worker waits before starting a second cycle. After both cycles, the order appears in **Available orders** for all eligible Couriers until one accepts. Empty cycles are not counted. Acceptance revalidates eligibility and capacity transactionally, preventing duplicate assignment. Proposal history, cycles and assignment generations are persisted in the database.

### WP4 — Re-weighing & Return to Origin (RTO)

A Courier can record actual weight once during the `initiated` or `in_progress` phase. When an overweight incident requires an additional payment, the order enters `rto_hold`. The fee is calculated as:

```text
Additional fee = max(0, recalculated price - initially paid price)
               + distance in km × rate per km
```

An unpaid incident remains on hold with the assigned Courier. After payment, an order that fits the vehicle and route capacity returns to its previous delivery state. If capacity is exceeded, the Courier must confirm that the parcel remains at the original pickup and release it for reassignment after any additional payment has been settled. Dispatch uses the measured weight and a new assignment generation, retaining earlier history and excluding the releasing Courier for that generation. The Client does not pay again for the same resolved incident and the new Courier does not re-weigh the parcel.

Admin analytics include order states, confirmed revenue, monthly revenue, fleet distribution, average delivery time and RTO rates. CSV operations cover users, Staff, vehicles and orders. Import templates are available in the Admin interface; invalid rows reject the entire import, imported vehicles start pending and imported orders start unpaid. Password hashes are not included in exports.

## 4. Local installation (Windows / XAMPP)

### Requirements

- XAMPP with Apache, MySQL/MariaDB and PHP 8.1 or later.
- PHP extensions: `pdo_mysql`, `curl`, `fileinfo`, `zlib`; `gd` with JPEG/PNG support is recommended. `pdo_sqlite` is needed for the PHP CLI tests using in-memory SQLite.
- Enable `file_uploads`, set `upload_max_filesize=5M` and `post_max_size=12M` in `php.ini`.
- Apache `mod_rewrite` and `.htaccess` overrides must be enabled for private-page routing.
- Internet access for the external map/routing and payment services. No Composer or npm installation is required.

### 4.1. Application and database

1. Clone or extract the project into `C:\xampp\htdocs\movio`.
2. Start Apache and MySQL from the XAMPP Control Panel.
3. Open [phpMyAdmin](http://127.0.0.1/phpmyadmin/).
4. Import `database/schema.sql` (it creates the `movio` database).
5. Select `movio` and import `database/seed.sql` once.
6. Install the companion demo documents as described below, configure MockGateway and start the Dispatch worker.
7. Open [Movio](http://127.0.0.1/movio/). Use the same host (`127.0.0.1`) throughout to avoid session-cookie mismatches. Do not open the HTML files directly with `file://`.

**Existing installation:** stop the worker and back up the database and private files before recreating a disposable local `movio` database. The canonical schema and seed are sufficient for a fresh installation; no migration scripts are required. The seed is designed for an empty database and must not be imported twice. Do not drop a database containing information you need.

The default PDO settings in `config/database.php` are host `127.0.0.1`, database `movio`, user `root` and an empty password (local XAMPP only). Override using `DB_HOST`, `DB_NAME`, `DB_USER` and `DB_PASS` in the local PHP environment if required.

### 4.2. Demonstration documents (required for the complete seed)

The companion archive `Movio_seed_demonstrativo.zip` is distributed separately from the Git repository and should accompany the final submission. Its SQL file is already included in the repository as `database/seed.sql`.

Copy the two directories from the archive's `private/` folder to:

```text
C:\xampp\private\movio-vehicle-documents\
C:\xampp\private\movio-epods\
```

They contain 34 synthetic insurance/inspection PDFs and 100 synthetic e-POD images. Preserve the generated file names, merge with existing directories if necessary, and keep the runtime files outside `htdocs`. Apache needs read/write access. If `VEHICLE_DOCUMENTS_DIR` or `EPOD_STORAGE_DIR` is configured, copy the files to those locations instead. The seed references these exact file names; without them motorized vehicles may be ineligible for Dispatch and historical delivery proofs will not open.

### 4.3. MockGateway configuration

Create a custom test gateway (from scratch, not a provider template). See the [creation guide](https://mockgateway.com/guide/create-payment-gateway). Set currency to EUR and configure request fields:

| Field | Type |
|---|---|
| `amount` | Number, accepts decimals |
| `currency` | String, three characters |
| `order_ref` | String |
| `success_redirect` | URL |

Map `amount` to the amount field and `success_redirect` to the redirect URL field. Use `http://127.0.0.1/movio/client-orders.html` as the default fallback redirect.

Configure the response templates as follows.

**Init response:**

```json
{
  "txn_id": "{{payment_id}}",
  "txn_status": "{{status}}",
  "payment_url": "{{payment_url}}",
  "amount_charged": "{{amount}}",
  "currency": "{{currency}}"
}
```

**Verify response:**

```json
{
  "txn_id": "{{payment_id}}",
  "txn_status": "{{status}}",
  "amount_charged": "{{amount}}",
  "currency": "{{currency}}"
}
```

Obtain the slug and API key from the gateway's Integration tab. Add the following to the local Apache configuration (for example `C:\xampp\apache\conf\httpd.conf`) and restart Apache. Replace the placeholders with your own test gateway credentials:

```apache
SetEnv MOCKGATEWAY_SLUG "YOUR_GATEWAY_SLUG"
SetEnv MOCKGATEWAY_API_KEY "YOUR_TEST_API_KEY"
SetEnv APP_BASE_URL "http://127.0.0.1/movio"
```

The default gateway API base is `https://mockgateway.com/api/base`; override `MOCKGATEWAY_BASE_URL` only when needed. Each installer can use their own test gateway with the same contract. Do not commit credentials. Allow pop-ups for the local site to support the checkout tab. The callback uses `api/payments/return.php?movio_payment_id=...` and verifies the transaction before confirming payment. Historical seeded payment references are synthetic and are not actual gateway sessions.

### 4.4. Start the Dynamic Dispatch worker

Open PowerShell in the project directory and run:

```powershell
& "C:\xampp\php\php.exe" bin/dispatch-delivery-proposals.php
```

Keep the terminal open while testing automatic dispatch. Stop with `Ctrl+C`. For one manual run use:

```powershell
& "C:\xampp\php\php.exe" bin/dispatch-delivery-proposals.php --once
```

The worker uses the same database configuration as the application and a MySQL named lock to prevent concurrent worker instances. If using non-default database credentials, configure them in the CLI environment as well. Keep the worker stopped initially to inspect the exact seeded state before dispatch starts changing orders.

OSRM uses the configured road-routing service; `OSRM_BASE_URL` can override the default endpoint. No local OSRM installation is required. External service availability can affect route quotes and maps.

## 5. Demo accounts

**All 37 seeded users share the same password: `MovioDemo2026!`**

Sign in using the email listed below. Pending and rejected users cannot sign in until approved. These credentials are for the local academic demonstration only and must not be used in production.

### Admins

| Name | Email | Approval |
|---|---|---|
| Rita Ferreira | `rita.ferreira@example.test` | Approved |
| Leonor Matos | `leonor.matos@example.test` | Approved |

### Staff

| Name | Email | Approval |
|---|---|---|
| João Martins | `joao.martins@example.test` | Approved |
| Inês Oliveira | `ines.oliveira@example.test` | Approved |
| Filipe Sousa | `filipe.sousa@example.test` | Approved |
| Teresa Almeida | `teresa.almeida@example.test` | Pending |
| Paulo Gomes | `paulo.gomes@example.test` | Rejected |

### Couriers

| Name | Email | Approval | Simulated initial location | Initial situation |
|---|---|---|---|---|
| Diogo Costa | `diogo.costa@example.test` | Approved | Porto | Available |
| Martim Fernandes | `martim.fernandes@example.test` | Approved | Vila Nova de Gaia | Available |
| Alberto Costa | `alberto.costa@example.test` | Approved | Braga | Active route #47 |
| Eduardo Aquino Cossa | `eduardo.aquino.cossa@example.test` | Approved | Coimbra | Available |
| Gabri Veiga | `gabri.veiga@example.test` | Approved | Vigo, Galicia (Spain) | Planning route #49 |
| Borja Sainz | `borja.sainz@example.test` | Approved | Madrid (Spain) | Available |
| Carolina Teixeira | `carolina.teixeira@example.test` | Approved | Lisbon | Active route #48 |
| Duarte Moreira | `duarte.moreira@example.test` | Approved | Faro, Algarve | Planning route #50 |
| Mafalda Ribeiro | `mafalda.ribeiro@example.test` | Pending | Aveiro | Pending account |
| Tomás Nogueira | `tomas.nogueira@example.test` | Rejected | Guimarães | Rejected account |

### Clients

| Name | Email | Approval |
|---|---|---|
| Mariana Silva | `mariana.silva@example.test` | Approved |
| André Silva | `andre.silva@example.test` | Approved |
| Sofia Rocha | `sofia.rocha@example.test` | Approved |
| Bernardo Lima | `bernardo.lima@example.test` | Approved |
| Catarina Lopes | `catarina.lopes@example.test` | Approved |
| Inês Cardoso | `ines.cardoso@example.test` | Approved |
| Beatriz Faria | `beatriz.faria@example.test` | Approved |
| Pedro Azevedo | `pedro.azevedo@example.test` | Approved |
| Ana Filipa Costa | `ana.filipa.costa@example.test` | Approved |
| João Costa | `joao.costa@example.test` | Approved |
| Joana Ribeiro | `joana.ribeiro@example.test` | Approved |
| Cláudio Ramos | `claudio.ramos@example.test` | Approved |
| Francisco Pinto | `francisco.pinto@example.test` | Approved |
| Matilde Correia | `matilde.correia@example.test` | Approved |
| Gonçalo Marques | `goncalo.marques@example.test` | Approved |
| Maria Rodrigues | `maria.rodrigues@example.test` | Approved |
| Afonso Carvalho | `afonso.carvalho@example.test` | Approved |
| Sara Fernandes | `sara.fernandes@example.test` | Approved |
| António Reis | `antonio.reis@example.test` | Approved |
| Laura Machado | `laura.machado@example.test` | Approved |

## 6. Demonstration scenarios

The seed contains 37 users, 9 driving licences, 20 vehicles (3 Bikes, 5 Motos, 9 Vans and 3 Trucks), 50 routes, 150 orders, 300 products, 160 payment records, 100 proofs of delivery, 10 RTO incidents and proposal history. Historical deliveries span January–December 2026.

| Order(s) | Initial scenario | Suggested account / action |
|---|---|---|
| #1141 | In Progress, not yet weighed | Alberto Costa: record actual weight; Client Mariana Silva. |
| #1142 | RTO hold, declared 28 kg / measured 34 kg, exceeds Moto capacity | Mariana Silva pays €2.25; Alberto Costa releases the parcel for reassignment after confirming the original pickup. |
| #1143, #1144 | RTO hold, vehicle capacity sufficient | Sofia Rocha and Bernardo Lima settle their respective fees; Carolina Teixeira resumes delivery. |
| #1145–1146 | Planning route #49 | Gabri Veiga: demonstrate route pooling, capacity and OSRM stops. |
| #1147–1148 | Planning route #50 | Duarte Moreira: demonstrate a Truck route. |
| #1149–1152 | General availability after two exclusive cycles | Compare Available orders across eligible Couriers, then accept once. |
| #1153–1160 | Paid, awaiting exclusive offers | Start the worker and observe proximity-based dispatch. |
| #1161–1170 | Historical pending payment attempts | Not eligible for Dispatch; these do not have valid hosted checkout sessions. |
| #1171–1180 | Failed payments | Demonstrate order/payment history. |
| #1181–1185 | Cancelled orders | Demonstrate history and filters. |
| #1186–1190 | No payment yet | Demonstrate a new MockGateway checkout. |
| #1065, #1085 | Historical capacity-based reassignment | Review completed delivery and proposal history. |

Use Rita Ferreira to demonstrate Admin analytics and Staff management; João Martins to demonstrate Courier, licence and vehicle approvals (Mafalda Ribeiro has a pending Courier account). Use a new order for a complete live payment-to-delivery demonstration. Seeded states will change as the worker runs or users perform operations. For repeatable demonstrations, restore a clean local database from the original schema and seed (after backing up any needed data).

All account details, city-level locations, registrations, licence numbers, documents, signatures, deliveries and transactions are fictional test data. Some display names reference public figures without any association with their real identities or residences. Historical distances are simulated estimates; new quotes and route maps use OSRM. Demo documents are not valid insurance/inspection certificates and synthetic e-PODs do not represent real deliveries.

## 7. Tests and verification

Run from the repository root with the XAMPP PHP executable:

```powershell
& "C:\xampp\php\php.exe" tests\php-cli.php
```

This test suite uses in-memory SQLite and temporary files, without connecting to MySQL. It covers backend validation, authorization, eligibility, capacity, route sequencing and proof validation, among other rules.

MySQL integration checks (use a disposable local database with the schema and seed installed; stop the dispatch worker first):

```powershell
& "C:\xampp\php\php.exe" tests\wp3-proximity-allocation-db.php
& "C:\xampp\php\php.exe" tests\wp3-delivery-proposals-db.php
& "C:\xampp\php\php.exe" tests\wp3-session-revalidation-db.php
```

These scripts exercise proximity selection, offer lifecycle, general availability and session revalidation using temporary fixtures and transaction rollbacks. Live OSRM and MockGateway operations also require browser integration tests. Recommended smoke test: register or sign in as Client, create and pay an order, accept it as an eligible Courier, plan and start a route, confirm pickup, submit e-POD, complete delivery and verify Client tracking and Admin analytics. Repeat with an overweight order and an additional payment.

To verify the initial import, run in phpMyAdmin:

```sql
SELECT COUNT(*) FROM users;     -- 37
SELECT COUNT(*) FROM vehicles;  -- 20
SELECT COUNT(*) FROM orders;    -- 150
SELECT COUNT(*) FROM routes;    -- 50
SELECT COUNT(*) FROM products;  -- 300
SELECT COUNT(*) FROM epods;     -- 100
```

## 8. Project structure

```text
movio/
├── api/          PHP REST controllers and session/role checks
├── bin/          Dynamic Dispatch CLI worker
├── config/       Database connection configuration
├── css/          Website and CMS styles
├── database/     schema.sql and seed.sql (canonical clean installation)
├── img/          Public interface images
├── js/           Browser logic, API integration, maps and dashboards
├── lib/          Frontend libraries
├── src/
│   ├── BLL/      Business services and validation
│   ├── DAL/      PDO data-access repositories
│   └── Services/ External integrations and private file storage
├── tests/        CLI and MySQL integration tests
├── *.html       Public, account and role-specific pages
└── README.md
```

Key pages: `index.html`, `about.html`, `team.html`, `tracking.html`, `login.html`, `register.html`, `profile.html`, `client.html`, `client-order.html`, `client-orders.html`, `courier.html`, `courier-route.html`, `courier-vehicles.html`, `staff.html`, `staff-approvals.html`, `staff-notifications.html`, `admin.html` and `admin-users.html`.

The database includes 16 tables and two paid-order availability views: `courier_available_orders` for exclusive dispatch and `courier_general_available_orders` for general availability.

## 9. Scope and limitations

Movio is an academic local demonstration, not a production logistics or payment platform. Payments are simulated, location is based on stored coordinates rather than live GPS, vehicle capacities and licence compatibility are project conventions, and route sequencing is heuristic. External OSRM/MockGateway availability may affect live demonstrations. Production deployment would require further operational and security hardening. Never use real credentials, payment information or private documents in the public demo repository.
