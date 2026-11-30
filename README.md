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
- `sql/schema.sql` - tables
- `sql/seed.sql` - sample data

## Local Setup (XAMPP)
1. Clone this repo into `C:\xampp\htdocs\pestapp`
2. Copy `api/config.local.example.php` to `api/config.local.php`
3. In phpMyAdmin (`http://localhost:8080/phpmyadmin/`), create a database named `pestapp`
4. Select it, Import `sql/schema.sql`, then Import `sql/seed.sql`
5. Open `http://localhost:8080/pestapp/`

Demo logins (password `demo123`): `manager@pestapp.test`, `tyler@pestapp.test`
