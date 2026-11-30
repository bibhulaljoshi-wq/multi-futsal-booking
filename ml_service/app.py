from typing import Any, Dict, List, Optional
from fastapi import FastAPI
from pydantic import BaseModel

from ml_engine import cluster_customers, predict_demand, train_demand_model

app = FastAPI(title="FutsalPro ML Service", version="1.0.0")


class DemandRequest(BaseModel):
    scope: str = "global"
    target_date: str
    retrain: bool = False
    courts: List[Dict[str, Any]]
    bookings: List[Dict[str, Any]]


class ClusterRequest(BaseModel):
    scope: str = "global"
    bookings: List[Dict[str, Any]]


@app.get("/health")
def health() -> Dict[str, Any]:
    return {"ok": True, "service": "futsalpro-ml", "status": "running"}


@app.post("/api/ml/train-demand")
def api_train_demand(req: DemandRequest) -> Dict[str, Any]:
    return train_demand_model(req.scope, req.bookings, req.courts)


@app.post("/api/ml/predict-demand")
def api_predict_demand(req: DemandRequest) -> Dict[str, Any]:
    return predict_demand(req.scope, req.target_date, req.courts, req.bookings, retrain=req.retrain)


@app.post("/api/ml/cluster-customers")
def api_cluster_customers(req: ClusterRequest) -> Dict[str, Any]:
    return cluster_customers(req.scope, req.bookings)
