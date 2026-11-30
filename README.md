# FutsalPro — AI-Powered Multi-Futsal Booking System

An upgraded Multi-Futsal Booking Platform built on **Core PHP 8+**, **MySQL / MariaDB**, **HTML5 / CSS3 / Vanilla JavaScript**, and **Python (Scikit-learn, Pandas, NumPy, FastAPI)** for demand forecasting and customer segmentation.

The upgrade preserves all existing single-futsal data (customers, courts, historical bookings, payments, coupons, and news posts) while extending the architecture to support multiple futsal businesses, multiple locations with interactive maps, multiple courts per venue, strict First-Come-First-Served (FCFS) concurrency locking, recommendations, machine learning analytics, and an AI futsal assistant.

---

## Core Architecture & Features

### 1. Role-Based Access Control (RBAC)
- **Super Admin (`super_admin`)**: Approve or reject futsal registrations, manage owners and customers, inspect all courts/bookings, manage coupons and news posts, configure global hold/refund rules, and run platform-wide ML forecasts (`admin/`).
- **Futsal Owner (`owner`)**: Register multiple futsal venues with map coordinates and facilities, manage multiple courts, set weekly operating hours and per-slot custom pricing, handle bookings & refunds, reply to customer reviews, and view venue-scoped Random Forest & K-Means analytics (`owner/`).
- **Customer (`customer`)**: Discover futsals on an interactive Leaflet map, filter by Haversine distance, compare up to 4 futsals side-by-side, receive personalized recommendations, book specific courts via FCFS holds, pay via eSewa Sandbox or instant local checkout, manage policy-based cancellations, submit verified reviews, and chat with the AI assistant.

### 2. Implemented Algorithms
- **Haversine Distance Algorithm** (`includes/helpers.php`, `includes/futsal_repository.php`, `assets/js/location.js`):
  Captures browser GPS coordinates with permission (plus a manual area/city fallback when declined), calculates great-circle distances in kilometers, sorts nearest venues first, and renders distance filters, map markers, and Google Maps directions links.
- **Content-Based Filtering Recommendation System** (`includes/recommendations.php`, `api/recommendations.php`):
  Scores approved futsals using weighted normalized factors (`Location 35%`, `Rating 25%`, `Price Suitability 20%`, `Availability & Features 20%`) computed directly from live database venue records, court rates, customer `user_preferences`, and historical bookings, returning percentage match scores, per-factor bars, human-readable explanations, and open time slots.
- **First-Come-First-Served (FCFS) Booking Concurrency** (`includes/booking_service.php`, `booking_slot_locks`, overlap triggers):
  Uses MySQL transactions, `SELECT ... FOR UPDATE` row-level locks, per-hour `UNIQUE KEY uniq_active_court_slot` constraints on `booking_slot_locks`, and `BEFORE INSERT/UPDATE` triggers to prevent double bookings. Temporary `pending` reservations automatically expire after `pending_hold_minutes` (default `10` minutes), releasing slot locks back immediately.
- **Random Forest Regression Demand Prediction** (`ml_service/ml_engine.py`, `includes/ml_bridge.php`, `api/ml.php`):
  Trains `RandomForestRegressor` (Scikit-learn) using `day_of_week`, `hour`, `month`, `prev_booking_counts`, `historical_demand`, `futsal_id`, `court_id`, and `is_holiday`. Saves trained `.joblib` artifacts to `ml_service/models/`, logs forecasts to `prediction_logs`, provides one-click retraining, and honestly reports `insufficient_data` when fewer than 10 confirmed/paid historical bookings exist for a venue.
- **K-Means Customer Segmentation** (`ml_service/ml_engine.py`, `includes/ml_bridge.php`):
  Clusters customers using standardized features (`booking_frequency`, `avg_booking_price`, `preferred_hour`, `weekend_ratio`, `cancellation_rate`, and `preferred_location`) into segments (`Regular Customers`, `Weekend Customers`, `Evening Customers`, `Occasional Customers`), displaying small-dataset notices transparently when customer count is small and enforcing owner/super-admin RBAC boundaries.
- **AI Futsal Assistant Chatbot** (`api/chatbot.php`, `assistant.php`, floating chat drawer in `includes/layout.php`):
  Queries live venue availability, dynamic slot prices, distances, recommendations, customer booking history, and cancellation policies from MySQL. Supports optional server-side LLM API enhancement (`GEMINI_API_KEY` or `OPENAI_API_KEY` via `.env`, never exposed to browser JS) and falls back cleanly to a deterministic database-backed assistant when no API key is configured. Always requires explicit confirmation before creating an FCFS booking draft.

---

## Setup & Installation (XAMPP + Windows)

### 1. Environment Configuration
1. Copy `.env.example` to `.env`:
   ```powershell
   Copy-Item .env.example .env
   ```
2. Update `.env` if needed for custom MySQL credentials, eSewa Sandbox keys, or optional server-side LLM API keys (`GEMINI_API_KEY` / `OPENAI_API_KEY`).

### 2. Database Migration (Non-Destructive)
Ensure Apache and MySQL are running in XAMPP, then run the idempotent migration runner:
```powershell
C:\xampp\php\php.exe database\migrate.php
```
This safely preserves all original rows in `users`, `admins`, `courts`, `bookings`, `payments`, `coupons`, `user_assigned_coupons`, and `posts`, applies all schema upgrades, creates new multi-futsal tables (`futsals`, `futsal_locations`, `operating_hours`, `time_slots`, `booking_slot_locks`, `reviews`, `favorites`, `user_preferences`, `booking_history`, `chatbot_conversations`, `prediction_logs`, `customer_segments`, `password_resets`, `system_settings`), and seeds multi-futsal venues and courts.

### 3. Python Machine Learning Microservice (FastAPI)
PHP connects to Python via FastAPI on `http://127.0.0.1:5001` (with automatic `ml_service/cli.py` subprocess fallback if the service is offline).

1. Create and populate the virtual environment (already set up in `ml_service/.venv`):
   ```powershell
   cd ml_service
   python -m venv .venv
   .venv\Scripts\pip.exe install -r requirements.txt
   ```
2. Start the FastAPI ML server:
   ```powershell
   ml_service\start_ml_service.bat
   ```
   Or directly:
   ```powershell
   ml_service\.venv\Scripts\uvicorn.exe app:app --app-dir ml_service --host 127.0.0.1 --port 5001
   ```
   Verify health check at `http://127.0.0.1:5001/health`.

---

## Default Accounts (After Migration)

| Role | Email | Default Password / Source | Portal |
| :--- | :--- | :--- | :--- |
| **Super Admin** | `admin@futsal.local` | Synced from `admins` (`admin123`) | `admin/index.php` |
| **Futsal Owner** | `owner1@futsalpro.local` | `owner123` | `owner/index.php` |
| **Futsal Owner** | `owner2@futsalpro.local` | `owner123` | `owner/index.php` |
| **Futsal Owner** | `owner3@futsalpro.local` | `owner123` | `owner/index.php` |
| **Customer** | Existing DB customers / Sign Up | Preserved password hashes | `dashboard.php` |
