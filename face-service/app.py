import hmac
import os
import threading
from typing import List

import cv2
import numpy as np
from fastapi import FastAPI, File, Header, HTTPException, UploadFile

TOKEN = os.environ.get("FACE_SERVICE_TOKEN", "")
DET_MODEL = os.environ.get("FACE_DET_MODEL", "/models/face_detection_yunet_2023mar.onnx")
REC_MODEL = os.environ.get("FACE_REC_MODEL", "/models/face_recognition_sface_2021dec.onnx")
MAX_SIDE = 640

detector = cv2.FaceDetectorYN.create(DET_MODEL, "", (320, 320), 0.85, 0.3, 10)
recognizer = cv2.FaceRecognizerSF.create(REC_MODEL, "")
lock = threading.Lock()

app = FastAPI(title="techmcrae-face")


def check_token(token: str) -> None:
    if not TOKEN or not hmac.compare_digest(token, TOKEN):
        raise HTTPException(status_code=401, detail="invalid service token")


def analyze_image(img: np.ndarray) -> dict:
    h, w = img.shape[:2]
    scale = MAX_SIDE / max(h, w)
    if scale < 1:
        img = cv2.resize(img, (int(w * scale), int(h * scale)))
        h, w = img.shape[:2]

    with lock:
        detector.setInputSize((w, h))
        _, faces = detector.detect(img)
        if faces is None or len(faces) == 0:
            return {"faces": 0}

        face = max(faces, key=lambda f: f[2] * f[3])
        aligned = recognizer.alignCrop(img, face)
        feat = recognizer.feature(aligned).flatten().astype(np.float64)

    norm = np.linalg.norm(feat)
    if norm > 0:
        feat = feat / norm

    eye_a_x, eye_b_x, nose_x = float(face[4]), float(face[6]), float(face[8])
    eye_dist = abs(eye_b_x - eye_a_x)
    yaw = (nose_x - (eye_a_x + eye_b_x) / 2) / eye_dist if eye_dist > 1 else 0.0

    return {
        "faces": int(len(faces)),
        "score": round(float(face[14]), 4),
        "yaw": round(yaw, 4),
        "face_ratio": round(float(face[2]) / w, 4),
        "embedding": [round(float(v), 7) for v in feat],
    }


@app.get("/health")
def health():
    return {"status": "ok", "model": "opencv-yunet+sface", "dim": 128}


@app.post("/analyze")
async def analyze(frames: List[UploadFile] = File(...), x_service_token: str = Header(default="")):
    check_token(x_service_token)
    if not 1 <= len(frames) <= 6:
        raise HTTPException(status_code=422, detail="send 1-6 frames")

    results = []
    for frame in frames:
        data = await frame.read()
        img = cv2.imdecode(np.frombuffer(data, np.uint8), cv2.IMREAD_COLOR)
        results.append({"faces": 0, "error": "unreadable image"} if img is None else analyze_image(img))

    return {"model": "opencv-sface", "dim": 128, "frames": results}