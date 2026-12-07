# UP Pest

A web app for commercial pest control companies to manage customers, properties,
jobs and application records, assign applicators, and plan routes.
CS480 Senior Project - Noah Hofmann.

## Tech Stack
- Frontend: HTML, CSS, JavaScript
- Backend: PHP
- Database: MySQL (MariaDB in XAMPP)

## How It Connects
HTML page → `api()` in `js/app.js` → `api/<thing>.php` → `api/config.php` → MySQL → JSON back to the page

## Project Structure
- `index.html` - login
- `dashboard.html` - manager home
- `route.html` - applicator home
- `css/style.css` - shared styles (phone-first)
- `js/app.js` - shared JavaScript (`api()`, `esc()`, `startPage()`)
- `api/config.php` - database connection and helper functions
- `api/config.local.php` - database login (not in git, copy from `config.local.example.php`)
- `api/login.php` - login, logout, current user
- `api/amounts.php` - spray amount rules: half-gallon rounding, expected gallons, overspray / ineffective warnings
- `api/routing.php` - route math: distances, day length, best stop order (shop = center of Kaukauna)
- `api/routes.php` - Optimize route, day summaries, and Auto-assign to crews (manager)
- `api/predict.php` - the learned gallon model (from `ml/`): predicted amounts per visit on the customer page, plus each crew's daily truck load
- `sql/schema.sql` - tables
- `sql/seed.sql` - sample data (generated - don't edit by hand)
- `tools/generate_data.php` - makes `sql/seed.sql`: a sample company with 2 seasons of visits (not uploaded to the server)
- `ml/` - Python gallon predictions: trains and tests the model, saves it for the app (see `ml/README.md`; not uploaded to the server)

## Local Setup (XAMPP)
1. Clone this repo into `C:\xampp\htdocs\pestapp`
2. Copy `api/config.local.example.php` to `api/config.local.php`
3. In phpMyAdmin (`http://localhost:8080/phpmyadmin/`), create a database named `pestapp`
4. Select it, Import `sql/schema.sql`, then Import `sql/seed.sql`
5. Open `http://localhost:8080/pestapp/`

Demo logins (password `demo123`): `manager@pestapp.test`, `tyler@pestapp.test`, `emma@pestapp.test`,
`megan@pestapp.test`, `jake@pestapp.test`, `luis@pestapp.test` (Jake and Luis work as a two-person crew)

## Regenerating the Sample Data
From the project folder: `C:\xampp\php\php.exe tools\generate_data.php > sql\seed.sql`,
then import `sql/schema.sql` and `sql/seed.sql` again (this wipes all data).

## Deploying (InfinityFree)
Upload the `.html` files and the `api`, `css`, `js` folders to `htdocs/pestapp/`.
Don't upload `.git`, `sql`, `tools`, `ml`, or your local `api/config.local.php` - the server keeps its own.
After importing the SQL on the server, also import `ml/prediction_models.sql`.
Open `api/check.php` to confirm the database connects.
