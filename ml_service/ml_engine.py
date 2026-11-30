import json
import os
from datetime import datetime, timedelta
from typing import Any, Dict, List, Optional

import joblib
import numpy as np
import pandas as pd
from sklearn.cluster import KMeans
from sklearn.ensemble import RandomForestRegressor
from sklearn.metrics import mean_absolute_error, r2_score, silhouette_score
from sklearn.model_selection import train_test_split
from sklearn.preprocessing import StandardScaler

MODELS_DIR = os.path.join(os.path.dirname(os.path.abspath(__file__)), "models")
os.makedirs(MODELS_DIR, exist_ok=True)

MIN_BOOKINGS_FOR_RF = 10
OPEN_HOURS = list(range(6, 22))  # 06:00 to 21:00 start hours

# Nepal / standard public holiday MM-DD reference set (expandable)
HOLIDAY_MMDD = {
    "01-01", "01-15", "02-19", "03-08", "04-14", "05-01",
    "05-29", "09-19", "10-10", "10-20", "11-01", "12-25",
}


def _is_holiday_date(dt: datetime) -> int:
    if dt.weekday() == 5:  # Saturday (main weekly holiday in Nepal)
        return 1
    if dt.strftime("%m-%d") in HOLIDAY_MMDD:
        return 1
    return 0


def _demand_level(val: float) -> str:
    if val >= 0.75:
        return "Peak"
    if val >= 0.45:
        return "High"
    if val >= 0.20:
        return "Medium"
    return "Low"


def _build_rf_training_frame(bookings: List[Dict[str, Any]], courts: List[Dict[str, Any]]) -> pd.DataFrame:
    if not bookings or not courts:
        return pd.DataFrame()

    df_b = pd.DataFrame(bookings)
    df_b = df_b[df_b["status"].isin(["paid", "confirmed", "completed"])].copy()
    if df_b.empty:
        return pd.DataFrame()

    df_b["booking_date_dt"] = pd.to_datetime(df_b["booking_date"])
    df_b["start_hour"] = df_b["start_time"].astype(str).str.slice(0, 2).astype(int)
    df_b["end_hour"] = df_b["end_time"].astype(str).str.slice(0, 2).astype(int)

    # Expand multi-hour bookings into hourly slots
    expanded_rows = []
    for _, row in df_b.iterrows():
        sh = int(row["start_hour"])
        eh = max(sh + 1, int(row["end_hour"]))
        for h in range(sh, eh):
            if 6 <= h <= 21:
                expanded_rows.append({
                    "futsal_id": int(row["futsal_id"]),
                    "court_id": int(row["court_id"]),
                    "booking_date": row["booking_date_dt"].strftime("%Y-%m-%d"),
                    "hour": h,
                    "booked": 1.0,
                })

    if not expanded_rows:
        return pd.DataFrame()

    df_exp = pd.DataFrame(expanded_rows)
    booked_lookup = df_exp.groupby(["court_id", "booking_date", "hour"])["booked"].sum().to_dict()

    # Use active dates where bookings occurred across courts represented in those bookings
    court_map = {int(c["id"]): int(c["futsal_id"]) for c in courts}
    active_courts = sorted(set(df_exp["court_id"].tolist()))
    active_dates = sorted(set(df_exp["booking_date"].tolist()))

    grid_rows = []
    for cid in active_courts:
        fid = court_map.get(cid, int(df_exp[df_exp["court_id"] == cid]["futsal_id"].iloc[0]))
        for d_str in active_dates:
            dt = datetime.strptime(d_str, "%Y-%m-%d")
            dow = dt.isoweekday()  # 1..7
            month = dt.month
            is_hol = _is_holiday_date(dt)
            for h in OPEN_HOURS:
                y = float(min(1.0, booked_lookup.get((cid, d_str, h), 0.0)))
                grid_rows.append({
                    "futsal_id": fid,
                    "court_id": cid,
                    "booking_date": d_str,
                    "day_of_week": dow,
                    "hour": h,
                    "month": month,
                    "is_holiday": is_hol,
                    "demand": y,
                })

    frame = pd.DataFrame(grid_rows).sort_values(["court_id", "booking_date", "hour"]).reset_index(drop=True)

    # Compute lag / rolling historical features chronologically (no future leakage)
    frame["prev_booking_counts"] = (
        frame.groupby(["court_id", "hour"])["demand"]
        .transform(lambda s: s.shift(1).rolling(3, min_periods=1).sum())
        .fillna(0.0)
    )
    frame["historical_demand"] = (
        frame.groupby(["court_id", "day_of_week", "hour"])["demand"]
        .transform(lambda s: s.shift(1).expanding().mean())
        .fillna(frame.groupby(["court_id", "hour"])["demand"].transform(lambda s: s.shift(1).expanding().mean()))
        .fillna(0.0)
    )
    return frame


def train_demand_model(scope_key: str, bookings: List[Dict[str, Any]], courts: List[Dict[str, Any]]) -> Dict[str, Any]:
    active_bookings = [b for b in bookings if b.get("status") in ("paid", "confirmed", "completed")]
    if len(active_bookings) < MIN_BOOKINGS_FOR_RF:
        return {
            "ok": True,
            "status": "insufficient_data",
            "scope": scope_key,
            "booking_count": len(active_bookings),
            "min_required": MIN_BOOKINGS_FOR_RF,
            "message": f"Insufficient historical booking data ({len(active_bookings)} confirmed/paid bookings found; minimum {MIN_BOOKINGS_FOR_RF} required to train Random Forest Regression).",
        }

    frame = _build_rf_training_frame(bookings, courts)
    if frame.empty or len(frame) < 20:
        return {
            "ok": True,
            "status": "insufficient_data",
            "scope": scope_key,
            "booking_count": len(active_bookings),
            "min_required": MIN_BOOKINGS_FOR_RF,
            "message": "Not enough hourly observations to train Random Forest model reliably yet.",
        }

    feature_cols = [
        "day_of_week",
        "hour",
        "month",
        "prev_booking_counts",
        "historical_demand",
        "futsal_id",
        "court_id",
        "is_holiday",
    ]
    X = frame[feature_cols]
    y = frame["demand"]

    X_train, X_test, y_train, y_test = train_test_split(X, y, test_size=0.2, random_state=42)

    model = RandomForestRegressor(
        n_estimators=150,
        max_depth=10,
        min_samples_leaf=2,
        random_state=42,
        n_jobs=-1,
    )
    model.fit(X_train, y_train)

    y_pred = model.predict(X_test)
    mae = float(mean_absolute_error(y_test, y_pred))
    r2 = float(r2_score(y_test, y_pred)) if len(np.unique(y_test)) > 1 else 0.0

    # Refit on 100% of available historical data for future forecasting
    model.fit(X, y)

    # Save historical lookup statistics for inference
    hist_slot_stats = (
        frame.groupby(["court_id", "day_of_week", "hour"])["demand"]
        .agg(["mean", "sum", "count"])
        .reset_index()
        .to_dict(orient="records")
    )
    court_hour_stats = (
        frame.groupby(["court_id", "hour"])["demand"]
        .agg(["mean", "sum", "count"])
        .reset_index()
        .to_dict(orient="records")
    )

    importances = {col: round(float(imp), 4) for col, imp in zip(feature_cols, model.feature_importances_)}
    meta = {
        "model_version": "rf-v1-" + datetime.now().strftime("%Y%m%d%H%M%S"),
        "trained_at": datetime.now().isoformat(),
        "scope": scope_key,
        "booking_count": len(active_bookings),
        "training_samples": int(len(frame)),
        "mae_score": round(mae, 4),
        "r2_score": round(r2, 4),
        "feature_importances": importances,
        "hist_slot_stats": hist_slot_stats,
        "court_hour_stats": court_hour_stats,
    }

    model_path = os.path.join(MODELS_DIR, f"rf_demand_{scope_key}.joblib")
    meta_path = os.path.join(MODELS_DIR, f"rf_meta_{scope_key}.json")
    joblib.dump(model, model_path)
    with open(meta_path, "w", encoding="utf-8") as fh:
        json.dump(meta, fh, indent=2)

    return {
        "ok": True,
        "status": "trained",
        "scope": scope_key,
        "model_version": meta["model_version"],
        "trained_at": meta["trained_at"],
        "booking_count": meta["booking_count"],
        "training_samples": meta["training_samples"],
        "mae_score": meta["mae_score"],
        "r2_score": meta["r2_score"],
        "feature_importances": importances,
    }


def predict_demand(
    scope_key: str,
    target_date: str,
    courts: List[Dict[str, Any]],
    bookings: List[Dict[str, Any]],
    retrain: bool = False,
) -> Dict[str, Any]:
    model_path = os.path.join(MODELS_DIR, f"rf_demand_{scope_key}.joblib")
    meta_path = os.path.join(MODELS_DIR, f"rf_meta_{scope_key}.json")

    if retrain or not (os.path.exists(model_path) and os.path.exists(meta_path)):
        train_res = train_demand_model(scope_key, bookings, courts)
        if train_res.get("status") != "trained":
            return train_res

    model = joblib.load(model_path)
    with open(meta_path, "r", encoding="utf-8") as fh:
        meta = json.load(fh)

    # Check if significant new bookings arrived since last training (>20% growth or >=5 new bookings)
    current_paid = len([b for b in bookings if b.get("status") in ("paid", "confirmed", "completed")])
    if not retrain and current_paid >= meta.get("booking_count", 0) + 5:
        train_res = train_demand_model(scope_key, bookings, courts)
        if train_res.get("status") == "trained":
            model = joblib.load(model_path)
            with open(meta_path, "r", encoding="utf-8") as fh:
                meta = json.load(fh)

    dt = datetime.strptime(target_date, "%Y-%m-%d")
    dow = dt.isoweekday()
    month = dt.month
    is_hol = _is_holiday_date(dt)

    slot_lookup = {
        (int(r["court_id"]), int(r["day_of_week"]), int(r["hour"])): r
        for r in meta.get("hist_slot_stats", [])
    }
    ch_lookup = {
        (int(r["court_id"]), int(r["hour"])): r
        for r in meta.get("court_hour_stats", [])
    }

    hourly_totals: Dict[int, float] = {h: 0.0 for h in OPEN_HOURS}
    court_predictions = []

    for c in courts:
        cid = int(c["id"])
        fid = int(c["futsal_id"])
        rows = []
        for h in OPEN_HOURS:
            st = slot_lookup.get((cid, dow, h)) or ch_lookup.get((cid, h)) or {}
            prev_cnt = float(st.get("sum", 0.0))
            hist_mean = float(st.get("mean", 0.0))
            rows.append({
                "day_of_week": dow,
                "hour": h,
                "month": month,
                "prev_booking_counts": min(3.0, prev_cnt),
                "historical_demand": hist_mean,
                "futsal_id": fid,
                "court_id": cid,
                "is_holiday": is_hol,
            })
        X_pred = pd.DataFrame(rows)
        preds = np.clip(model.predict(X_pred), 0.0, 1.0)
        for h, p in zip(OPEN_HOURS, preds):
            val = round(float(p), 3)
            hourly_totals[h] += val
            court_predictions.append({
                "futsal_id": fid,
                "court_id": cid,
                "court_name": c.get("name", f"Court {cid}"),
                "hour": h,
                "label": f"{h:02d}:00",
                "predicted_bookings": val,
                "demand_level": _demand_level(val),
            })

    num_courts = max(1, len(courts))
    hourly_summary = []
    for h in OPEN_HOURS:
        exp_cnt = round(hourly_totals[h], 3)
        avg_occ = exp_cnt / num_courts
        hourly_summary.append({
            "hour": h,
            "label": f"{h:02d}:00",
            "expected_bookings": exp_cnt,
            "occupancy_pct": round(avg_occ * 100, 1),
            "demand_level": _demand_level(avg_occ),
        })

    sorted_hours = sorted(hourly_summary, key=lambda x: x["expected_bookings"], reverse=True)
    peak_hours = [x["label"] for x in sorted_hours[:4]]
    low_hours = [x["label"] for x in sorted_hours[-4:]]

    return {
        "ok": True,
        "status": "predicted",
        "scope": scope_key,
        "target_date": target_date,
        "model_version": meta["model_version"],
        "trained_at": meta["trained_at"],
        "training_samples": meta["training_samples"],
        "booking_count": meta["booking_count"],
        "mae_score": meta["mae_score"],
        "r2_score": meta["r2_score"],
        "feature_importances": meta["feature_importances"],
        "total_expected_bookings": round(sum(hourly_totals.values()), 2),
        "peak_hours": peak_hours,
        "low_demand_hours": low_hours,
        "hourly_summary": hourly_summary,
        "court_predictions": court_predictions,
    }


def cluster_customers(scope_key: str, bookings: List[Dict[str, Any]]) -> Dict[str, Any]:
    if not bookings:
        return {
            "ok": True,
            "status": "insufficient_data",
            "scope": scope_key,
            "customer_count": 0,
            "message": "No customer bookings found yet for segmentation.",
        }

    df = pd.DataFrame(bookings)
    df["booking_date_dt"] = pd.to_datetime(df["booking_date"])
    df["dow"] = df["booking_date_dt"].dt.dayofweek + 1  # 1..7 (Sat=6, Sun=7)
    df["is_weekend"] = (df["dow"] >= 6).astype(int)
    df["start_hour"] = df["start_time"].astype(str).str.slice(0, 2).astype(int)
    df["is_cancelled"] = df["status"].isin(["cancelled", "expired"]).astype(int)
    df["total_amount"] = df["total_amount"].astype(float)
    df["area"] = df.get("area", pd.Series(["Unknown"] * len(df))).fillna("Unknown").astype(str)

    # Map preferred area to numeric code
    unique_areas = sorted(df["area"].unique().tolist())
    area_to_code = {a: idx for idx, a in enumerate(unique_areas)}

    customer_rows = []
    for uid, grp in df.groupby("user_id"):
        freq = int(len(grp))
        avg_price = float(grp["total_amount"].mean())
        pref_hour = int(round(grp["start_hour"].mean()))
        weekend_ratio = float(grp["is_weekend"].mean())
        cancel_rate = float(grp["is_cancelled"].mean())
        top_area = str(grp["area"].mode().iloc[0]) if not grp["area"].mode().empty else "Unknown"
        customer_rows.append({
            "user_id": int(uid),
            "customer_name": str(grp["customer_name"].iloc[0]) if "customer_name" in grp else f"User {uid}",
            "booking_frequency": freq,
            "avg_booking_price": round(avg_price, 2),
            "preferred_hour": pref_hour,
            "weekend_ratio": round(weekend_ratio, 4),
            "cancellation_rate": round(cancel_rate, 4),
            "preferred_location": top_area,
            "location_code": area_to_code.get(top_area, 0),
        })

    df_c = pd.DataFrame(customer_rows)
    n_customers = len(df_c)
    small_dataset_warning = n_customers < 8

    feature_cols = [
        "booking_frequency",
        "avg_booking_price",
        "preferred_hour",
        "weekend_ratio",
        "cancellation_rate",
        "location_code",
    ]
    X = df_c[feature_cols].values
    scaler = StandardScaler()
    X_scaled = scaler.fit_transform(X) if n_customers > 1 else X

    k = min(4, n_customers)
    kmeans = KMeans(n_clusters=k, random_state=42, n_init=10)
    labels = kmeans.fit_predict(X_scaled)
    df_c["cluster_id"] = labels

    sil_score = None
    if 2 <= k <= n_customers - 1:
        try:
            sil_score = round(float(silhouette_score(X_scaled, labels)), 4)
        except Exception:
            sil_score = None

    # Deterministically assign human-readable segment names from cluster centroids / behavior
    cluster_names = {}
    cluster_stats = df_c.groupby("cluster_id").agg({
        "booking_frequency": "mean",
        "weekend_ratio": "mean",
        "preferred_hour": "mean",
        "cancellation_rate": "mean",
    })
    remaining = list(cluster_stats.index)

    def _pick_cluster(cands, key_fn, reverse=True):
        return sorted(cands, key=key_fn, reverse=reverse)[0]

    # 1. Assign Regular Customers to highest-frequency cluster (>= 4 avg bookings)
    if remaining:
        reg_cid = _pick_cluster(remaining, lambda c: cluster_stats.loc[c, "booking_frequency"], reverse=True)
        if cluster_stats.loc[reg_cid, "booking_frequency"] >= 4:
            cluster_names[int(reg_cid)] = "Regular Customers"
            remaining.remove(reg_cid)

    # 2. Assign Weekend Customers to highest weekend-ratio cluster (>= 0.45)
    if remaining:
        wk_cid = _pick_cluster(remaining, lambda c: (cluster_stats.loc[c, "weekend_ratio"], cluster_stats.loc[c, "booking_frequency"]), reverse=True)
        if cluster_stats.loc[wk_cid, "weekend_ratio"] >= 0.45:
            cluster_names[int(wk_cid)] = "Weekend Customers"
            remaining.remove(wk_cid)

    # 3. Assign Evening Customers to highest preferred-hour cluster (>= 16.5)
    if remaining:
        ev_cid = _pick_cluster(remaining, lambda c: cluster_stats.loc[c, "preferred_hour"], reverse=True)
        if cluster_stats.loc[ev_cid, "preferred_hour"] >= 16.5:
            cluster_names[int(ev_cid)] = "Evening Customers"
            remaining.remove(ev_cid)

    # 4. Assign Occasional Customers to lowest-frequency remaining cluster
    if remaining:
        occ_cid = _pick_cluster(remaining, lambda c: cluster_stats.loc[c, "booking_frequency"], reverse=False)
        cluster_names[int(occ_cid)] = "Occasional Customers"
        remaining.remove(occ_cid)

    # 5. Descriptive fallback for any leftover clusters if traits overlapped
    used_names = set(cluster_names.values())
    for cid in remaining:
        row = cluster_stats.loc[cid]
        if row["preferred_hour"] < 12 and "Morning Customers" not in used_names:
            chosen = "Morning Customers"
        elif 12 <= row["preferred_hour"] < 16.5 and "Afternoon Customers" not in used_names:
            chosen = "Afternoon Customers"
        elif row["preferred_hour"] >= 16.5 and "Evening Customers" not in used_names:
            chosen = "Evening Customers"
        elif row["weekend_ratio"] >= 0.35 and "Weekend Customers" not in used_names:
            chosen = "Weekend Customers"
        else:
            fallback_pool = ["Regular Customers", "Evening Customers", "Weekend Customers", "Occasional Customers", f"Segment {cid + 1}"]
            chosen = next((n for n in fallback_pool if n not in used_names), f"Segment {cid + 1}")
        used_names.add(chosen)
        cluster_names[int(cid)] = chosen

    df_c["segment_name"] = df_c["cluster_id"].map(cluster_names)

    # Save K-Means artifacts
    joblib.dump({"scaler": scaler, "kmeans": kmeans, "cluster_names": cluster_names}, os.path.join(MODELS_DIR, f"kmeans_{scope_key}.joblib"))

    segment_counts = df_c["segment_name"].value_counts().to_dict()
    dataset_note = (
        f"Dataset currently has {n_customers} distinct booking customer(s). "
        + (
            "Note: Standard 4-cluster K-Means works best with 15+ distinct customers; with fewer than 4 customers, K-Means fits k=min(4, N) clusters and reflects preliminary behavior."
            if small_dataset_warning
            else "Sufficient customer diversity for 4-segment K-Means clustering."
        )
    )

    return {
        "ok": True,
        "status": "clustered",
        "scope": scope_key,
        "customer_count": n_customers,
        "n_clusters": k,
        "silhouette_score": sil_score,
        "small_dataset_warning": small_dataset_warning,
        "dataset_note": dataset_note,
        "segment_counts": segment_counts,
        "customers": df_c.drop(columns=["location_code"]).to_dict(orient="records"),
    }
