"""
Gallon predictions for new properties.
Run from the pestapp folder with MySQL running: python ml\\train_model.py
Trains on 2025, tests on 2026 against simpler methods, then saves the model
for the app and writes ml/prediction_models.sql for the live site.
"""

# model heavily developed and learned through scikit-learn https://scikit-learn.org/stable/supervised_learning.html

import argparse
import re
from datetime import datetime
from pathlib import Path
import numpy as np
import pandas as pd
from sklearn.ensemble import RandomForestRegressor
from sklearn.linear_model import LinearRegression
import matplotlib
matplotlib.use("Agg") # save charts to files
import matplotlib.pyplot as plt

PROJECT = Path(__file__).resolve().parent.parent
RESULTS = PROJECT / "ml" / "results"
SQL_OUT = PROJECT / "ml" / "prediction_models.sql"

TRAIN_YEAR = 2025
TEST_YEAR = 2026

# Load the data

QUERY = """
    SELECT js.type_id, t.name AS service, t.size_basis,
        js.gallons_applied AS gallons,
        j.job_id, j.property_id, j.scheduled_date, j.employee_id,
        j.wind_mph, j.temperature_f,
        p.lot_acres, p.house_sqft, p.heavy_woods, p.heavy_landscaping, p.near_water
    FROM job_services js
    JOIN jobs j ON j.job_id = js.job_id
    JOIN treatment_types t ON t.type_id = js.type_id
    JOIN properties p ON p.property_id = j.property_id
    WHERE j.status = 'completed' AND js.gallons_applied IS NOT NULL
    ORDER BY j.scheduled_date, j.job_id
"""

def read_db_login():
    """Read the database login from api/config.local.php."""
    text = (PROJECT / "api" / "config.local.php").read_text()
    # findall pulls the DB settings out of config.local.php
    login = dict(re.findall(r'define\("(DB_\w+)",\s*"([^"]*)"\)', text))
    return login

def connect(sqlite_path=None):
    """Connect to MySQL, or a SQLite copy for testing."""
    if sqlite_path:
        import sqlite3
        return sqlite3.connect(sqlite_path)

    import mysql.connector
    login = read_db_login()
    return mysql.connector.connect(host=login["DB_HOST"], user=login["DB_USER"],
                                   password=login["DB_PASS"], database=login["DB_NAME"])

def load_visits(conn):
    cursor = conn.cursor()
    cursor.execute(QUERY)
    columns = [c[0] for c in cursor.description]
    df = pd.DataFrame(cursor.fetchall(), columns=columns)

    numbers = ["gallons", "wind_mph", "temperature_f", "lot_acres", "house_sqft",
               "heavy_woods", "heavy_landscaping", "near_water"]
    df[numbers] = df[numbers].apply(pd.to_numeric)
    df["scheduled_date"] = pd.to_datetime(df["scheduled_date"])
    df["year"] = df["scheduled_date"].dt.year
    return df

# PHP builds the same list in api/predict.php
# other features

def size_class(basis, acres, sqft):
    """Same size rules as api/amounts.php."""
    if basis == "lot":
        if acres <= 0.5:
            return "small"
        if acres <= 1.25:
            return "medium"
        if acres < 1.5:
            return "medium_large"
        return "large"
    if basis == "house":
        if sqft <= 3750:
            return "small"
        if sqft < 5000:
            return "medium"
        return "large"
    return "any"

def build_features(df, basis, crews):
    """One row of features per visit, based on lot or house size."""
    acres = df["lot_acres"].fillna(0.75)
    sqft = df["house_sqft"].fillna(3500)
    wind = df["wind_mph"].fillna(0)
    sizes = [size_class(basis, a, s) for a, s in zip(acres, sqft)]

    X = pd.DataFrame(index=df.index)
    if basis == "lot":
        X["acres"] = acres
        X["size_medium"] = [1 if s == "medium" else 0 for s in sizes]
        X["size_medium_large"] = [1 if s == "medium_large" else 0 for s in sizes]
        X["size_large"] = [1 if s == "large" else 0 for s in sizes]
        X["heavy_woods"] = df["heavy_woods"]
        X["heavy_landscaping"] = df["heavy_landscaping"]
        X["near_water"] = df["near_water"]
        X["wind_8_12"] = ((wind >= 8) & (wind < 12)).astype(int)
        X["wind_12_16"] = ((wind >= 12) & (wind < 16)).astype(int)
    elif basis == "house":
        X["house_1000_sqft"] = sqft / 1000
        X["size_medium"] = [1 if s == "medium" else 0 for s in sizes]
        X["size_large"] = [1 if s == "large" else 0 for s in sizes]
        X["wind_over_12"] = (wind > 12).astype(int)
    else:
        # Indoor work still scales with the house
        X["house_1000_sqft"] = sqft / 1000

    X["temperature_f"] = df["temperature_f"].fillna(70)
    for crew in crews[1:]: # the first crew is the baseline
        X[f"crew_{crew}"] = (df["employee_id"] == crew).astype(int)
    return X

# Comparison methods

def history_predictions(train, test):
    """Each property's last 3 visits, or the service average with no history."""
    everything = pd.concat([train, test]).sort_values(["scheduled_date", "job_id"])
    average = train["gallons"].mean()
    predictions = {}
    # groupby runs once per property
    for _, visits in everything.groupby("property_id"):
        past = []
        for index, row in visits.iterrows():
            if index in test.index:
                predictions[index] = np.mean(past[-3:]) if past else average
            past.append(row["gallons"])
    return test.index.map(predictions)

def allowed_error(service_type, gallons, basis, acres, sqft):
    """How far off a prediction can be before the warning rules flag it."""
    if basis == "lot":
        return {"small": 2, "medium": 3, "medium_large": 3, "large": 4}[size_class(basis, acres, sqft)]
    return max(1.0, gallons * 0.40)

# Run everything

def main():
    parser = argparse.ArgumentParser(description="Train the gallon prediction models.")
    parser.add_argument("--sqlite", help="test with a SQLite copy of the data instead of MySQL")
    parser.add_argument("--no-save", action="store_true", help="don't write to the database")
    args = parser.parse_args()

    conn = connect(args.sqlite)
    df = load_visits(conn)
    RESULTS.mkdir(parents=True, exist_ok=True)
    print(f"Loaded {len(df):,} logged services "
          f"({df['scheduled_date'].min():%b %Y} - {df['scheduled_date'].max():%b %Y})\n")

    crews = sorted(df["employee_id"].dropna().unique().astype(int).tolist())
    accuracy_rows = []
    coefficient_rows = []
    deploy = {} # the final model for each service
    chart_data = {}

    # groupby makes one model per service
    for type_id, data in df.groupby("type_id"):
        service = data["service"].iloc[0]
        basis = data["size_basis"].iloc[0]
        train = data[data["year"] == TRAIN_YEAR]
        test = data[data["year"] == TEST_YEAR]
        if len(train) < 30 or len(test) < 30:
            print(f"{service}: not enough visits to test ({len(train)} in {TRAIN_YEAR}, {len(test)} in {TEST_YEAR})\n")
            continue

        X_train = build_features(train, basis, crews)
        X_test = build_features(test, basis, crews)
        y_test = test["gallons"]

        # The four methods
        predictions = {
            "Service average": np.full(len(test), train["gallons"].mean()),
            "Property history (level 2)": history_predictions(train, test),
            # fit learns from 2025 and predict guesses 2026
            "Linear regression (level 3)": LinearRegression().fit(X_train, train["gallons"]).predict(X_test),
            # random_state fixes the randomness so results repeat
            "Random forest (comparison)": RandomForestRegressor(n_estimators=200, min_samples_leaf=5, random_state=495)
                                          .fit(X_train, train["gallons"]).predict(X_test),
        }

        allowed = [allowed_error(type_id, g, basis, a, s)
                   for g, a, s in zip(y_test, test["lot_acres"].fillna(0.75), test["house_sqft"].fillna(3500))]

        print(f"{service}  (trained on {len(train):,} visits from {TRAIN_YEAR}, tested on {len(test):,} from {TEST_YEAR})")
        for method, predicted in predictions.items():
            # np.abs is how far off each guess was
            errors = np.abs(np.asarray(predicted) - y_test.to_numpy())
            mae = errors.mean()
            # mean of true or false is the share inside the warning range
            within = (errors < np.asarray(allowed)).mean() * 100
            print(f"   {method:<30} off by {mae:5.2f} gal on average   {within:5.1f}% within the warning limit")
            accuracy_rows.append({"service": service, "method": method, "test_visits": len(test),
                                  "avg_error_gallons": round(mae, 3), "pct_within_warning_limit": round(within, 1)})
        print()
        chart_data[service] = (y_test.to_numpy(), np.asarray(predictions["Linear regression (level 3)"]))

        # Retrain on every year for the app
        X_all = build_features(data, basis, crews)
        # coef_ is the weight per feature and intercept_ is the starting value
        final = LinearRegression().fit(X_all, data["gallons"])
        deploy[type_id] = (list(X_all.columns), final.coef_, final.intercept_)
        coefficient_rows.append({"service": service, "feature": "(intercept)", "coefficient": round(final.intercept_, 4)})
        for name, value in zip(X_all.columns, final.coef_):
            coefficient_rows.append({"service": service, "feature": name, "coefficient": round(value, 4)})

    # Save results
    accuracy = pd.DataFrame(accuracy_rows)
    coefficients = pd.DataFrame(coefficient_rows)
    accuracy.to_csv(RESULTS / "accuracy.csv", index=False)
    coefficients.to_csv(RESULTS / "coefficients.csv", index=False)
    save_charts(chart_data, coefficients)
    write_sql(deploy, accuracy, df)

    print("What the mosquito model learned (gallons added by each feature):")
    mosquito = coefficients[coefficients["service"].str.startswith("Mosquito")]
    for _, row in mosquito.iterrows():
        print(f"   {row['feature']:<20} {row['coefficient']:+8.2f}")
    print(f"\nSaved: {RESULTS / 'accuracy.csv'}, coefficients.csv, charts, and {SQL_OUT.name}")

    if not args.no_save and not args.sqlite:
        run_sql_file(conn)
        print("Saved the model to the prediction_models table.")
    conn.close()

def save_charts(chart_data, coefficients):
    """Predicted against actual for each service, and the mosquito coefficients."""
    green = "#1f8a5c"
    services = list(chart_data.keys())
    cols = min(3, len(services))
    rows = int(np.ceil(len(services) / cols))
    fig, axes = plt.subplots(rows, cols, figsize=(5 * cols, 4.4 * rows), squeeze=False)
    for ax, service in zip(axes.flat, services):
        actual, predicted = chart_data[service]
        top = max(actual.max(), predicted.max()) * 1.05
        ax.plot([0, top], [0, top], color="#999999", linewidth=1, label="Perfect prediction")
        ax.scatter(actual, predicted, s=10, alpha=0.35, color=green, edgecolors="none")
        ax.set_title(service, fontsize=11)
        ax.set_xlabel("Actual gallons (2026)")
        ax.set_ylabel("Predicted gallons")
        ax.grid(color="#eeeeee")
        ax.set_axisbelow(True)
        for side in ["top", "right"]:
            ax.spines[side].set_visible(False)
    for ax in list(axes.flat)[len(services):]:
        ax.axis("off")
    fig.suptitle(f"Linear model: trained on {TRAIN_YEAR}, predicting {TEST_YEAR}", fontsize=13)
    fig.tight_layout()
    fig.savefig(RESULTS / "predicted_vs_actual.png", dpi=130)
    plt.close(fig)

    mosquito = coefficients[coefficients["service"].str.startswith("Mosquito")
                            & (coefficients["feature"] != "(intercept)")]
    if len(mosquito):
        fig, ax = plt.subplots(figsize=(7, 0.42 * len(mosquito) + 1.2))
        ax.barh(mosquito["feature"], mosquito["coefficient"], color=green, height=0.6)
        ax.axvline(0, color="#999999", linewidth=1)
        ax.set_xlabel("Gallons added (per unit of the feature)")
        ax.set_title("Mosquito & Tick: what changes the gallons")
        ax.invert_yaxis()
        ax.grid(axis="x", color="#eeeeee")
        ax.set_axisbelow(True)
        for side in ["top", "right"]:
            ax.spines[side].set_visible(False)
        fig.tight_layout()
        fig.savefig(RESULTS / "mosquito_coefficients.png", dpi=130)
        plt.close(fig)

def write_sql(deploy, accuracy, df):
    """Write ml/prediction_models.sql to import on the live site."""
    lines = [
        "# Gallon prediction models made by ml/train_model.py on " + datetime.now().strftime("%Y-%m-%d %H:%M"),
        "# Import into the pestapp database to update the predictions",
        "",
        "CREATE TABLE IF NOT EXISTS `prediction_models` (",
        "  `type_id` int(11) NOT NULL,",
        "  `feature` varchar(40) NOT NULL, # (intercept) is the starting amount",
        "  `coefficient` decimal(12,5) NOT NULL, # gallons added per unit of the feature",
        "  PRIMARY KEY (`type_id`, `feature`)",
        ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;",
        "",
        "CREATE TABLE IF NOT EXISTS `prediction_runs` (",
        "  `type_id` int(11) NOT NULL PRIMARY KEY,",
        "  `trained_at` datetime NOT NULL,",
        "  `training_rows` int(11) NOT NULL,",
        "  `avg_error_gal` decimal(6,3) DEFAULT NULL, # model's average error",
        "  `history_error_gal` decimal(6,3) DEFAULT NULL # property history error to compare",
        ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;",
        "",
        "DELETE FROM `prediction_models`;",
        "DELETE FROM `prediction_runs`;",
        "",
    ]
    now = datetime.now().strftime("%Y-%m-%d %H:%M:%S")
    for type_id, (names, coefs, intercept) in deploy.items():
        rows = [f"({type_id}, '(intercept)', {intercept:.5f})"]
        rows += [f"({type_id}, '{name}', {value:.5f})" for name, value in zip(names, coefs)]
        lines.append("INSERT INTO `prediction_models` (`type_id`, `feature`, `coefficient`) VALUES\n"
                     + ",\n".join(rows) + ";")

        service = df.loc[df["type_id"] == type_id, "service"].iloc[0]
        result = accuracy[accuracy["service"] == service].set_index("method")["avg_error_gallons"]
        lines.append("INSERT INTO `prediction_runs` (`type_id`, `trained_at`, `training_rows`, `avg_error_gal`, `history_error_gal`) "
                     f"VALUES ({type_id}, '{now}', {int((df['type_id'] == type_id).sum())}, "
                     f"{result['Linear regression (level 3)']}, {result['Property history (level 2)']});")
        lines.append("")
    SQL_OUT.write_text("\n".join(lines))

def run_sql_file(conn):
    """Run ml/prediction_models.sql one statement at a time."""
    statements = [s.strip() for s in SQL_OUT.read_text().split(";")]
    cursor = conn.cursor()
    for statement in statements:
        code = "\n".join(line for line in statement.splitlines() if not line.strip().startswith("#"))
        if code.strip():
            cursor.execute(code)
    conn.commit()

if __name__ == "__main__":
    main()
