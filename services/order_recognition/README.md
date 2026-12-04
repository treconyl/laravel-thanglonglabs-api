# Order Recognition Service

Service FastAPI nho de backend Laravel goi khi can:

- doc QR tu anh upload
- tu tim vung tam anh, crop va can chinh phoi canh khi co the
- sinh perceptual fingerprint de debug/fallback
- sinh `SigLIP` image embedding tren CPU cho image matching server-side

## Chay local

```bash
cd services/order_recognition
python3 -m venv .venv
source .venv/bin/activate
pip install -r requirements.txt
uvicorn main:app --host 0.0.0.0 --port 8011 --reload
```

## Bien moi truong quan trong

```bash
RECOGNITION_MODEL_ID=google/siglip-base-patch16-224
RECOGNITION_MODEL_DEVICE=cpu
RECOGNITION_MODEL_CACHE_DIR=
RECOGNITION_TORCH_THREADS=2
```

- `RECOGNITION_MODEL_ID` co the la model Hugging Face hoac duong dan local da download san.
- Service se load model mot lan khi khoi dong.
- Neu deploy tren aaPanel/Supervisor, sau khi cap nhat code va pip package, restart daemon `weddingprint_recognition`.

## Endpoints

- `GET /health`
- `POST /extract`
  - field multipart: `file`
  - service se:
    - doc QR tren anh goc
    - co gang tim tam anh lon nhat trong khung
    - warp perspective ve anh phang hon
    - moi tinh fingerprint va embedding SigLIP
