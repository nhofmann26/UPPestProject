# Gallon Predictions (Python)

Learns how many gallons each service takes from past visits, tests how accurate
that is, and saves the model for the app to use. Runs on the laptop only -
the live site never needs Python (PHP uses the saved numbers).

## Where the app uses it
On the **customer page**: when a property is added or edited, the model predicts
how many gallons each of its services should take per visit (and the product
amounts), from its lot size, house size and woods / landscaping / water. It
updates as the form is filled in, and each saved property shows its prediction.

The model is NOT used to check applicators' work. The "About X gal expected"
hint, the overspray / ineffective warnings, and the Dashboard truck load use the
property's own last 3 visits, or the size-based recommended amount for a property
with no history yet (`api/amounts.php`). That keeps those checks simple to explain,
and keeps the model for what it's for: predicting properties that haven't been sprayed.

## One-time setup
1. Install Python 3 from python.org (check "Add python.exe to PATH" during install).
2. From the `pestapp` folder:
   ```
   pip install -r ml\requirements.txt
   ```

## Training
XAMPP's MySQL must be running. From the `pestapp` folder:
```
python ml\train_model.py
```
It prints how accurate each method is, then:
- saves the model to the `prediction_models` / `prediction_runs` tables in the local database
- writes `ml/prediction_models.sql` - import this in InfinityFree's phpMyAdmin to update the live site
- saves `ml/results/`: `accuracy.csv`, `coefficients.csv`, and two charts for the report

Re-run it whenever there is new visit data. Importing `sql/schema.sql` again
empties the model tables, so run training (or import `prediction_models.sql`) after that.

## How it is tested
Trains on 2025 visits only, predicts every 2026 visit, and compares the average
error in gallons for four methods:

| Method | What it is |
|---|---|
| Service average | One number per service (the simplest possible guess) |
| Property history (level 2) | That property's last 3 visits |
| Linear regression (level 3) | Learned from lot size, house size, woods, landscaping, water, wind, temperature and crew |
| Random forest | A more complex model, for comparison only (can't be stored as a few numbers for PHP) |

"Within the warning limit" = the prediction is close enough that the app's
overspray / ineffective rules would not flag the difference.

## Features (what the model looks at)
- **Mosquito (by lot):** acres, size class (medium / medium-large / large vs small),
  heavy woods, heavy landscaping, water nearby, wind 8-12 mph, wind 12-16 mph
- **Spider, wasp (by house):** house size in 1,000s of sq ft, size class, wind over 12 mph
- **Other services:** house size
- **All services:** temperature, crew (compared to the first crew)

Each coefficient = gallons added per 1 unit of that feature, so the model can be
read directly (e.g. `heavy_woods +5.1` = wooded properties take about 5 more gallons).
