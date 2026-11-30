import json
import sys

from ml_engine import cluster_customers, predict_demand, train_demand_model


def main() -> None:
    raw = sys.stdin.read()
    payload = json.loads(raw)
    task = payload.get("task")
    scope = payload.get("scope", "global")

    if task == "train_demand":
        res = train_demand_model(scope, payload.get("bookings", []), payload.get("courts", []))
    elif task == "predict_demand":
        res = predict_demand(
            scope,
            payload["target_date"],
            payload.get("courts", []),
            payload.get("bookings", []),
            retrain=bool(payload.get("retrain", False)),
        )
    elif task == "cluster_customers":
        res = cluster_customers(scope, payload.get("bookings", []))
    else:
        res = {"ok": False, "error": f"Unknown ML task: {task}"}

    print(json.dumps(res))


if __name__ == "__main__":
    main()
