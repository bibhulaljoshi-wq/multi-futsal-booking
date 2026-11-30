@echo off
cd /d "%~dp0"
echo Starting FutsalPro Python ML Service on http://127.0.0.1:5001 ...
".venv\Scripts\python.exe" -m uvicorn app:app --host 127.0.0.1 --port 5001
