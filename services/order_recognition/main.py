from __future__ import annotations

import base64
import os
from io import BytesIO
from typing import Any

import cv2
import numpy as np
from fastapi import FastAPI, File, HTTPException, UploadFile
from PIL import Image, ImageOps

app = FastAPI(title="WeddingPrint Order Recognition Service")

MAX_PROCESSING_SIDE = 1600
MIN_QUAD_AREA_RATIO = 0.12
MIN_FILL_RATIO = 0.72
MIN_SIDE_LENGTH = 40
PREVIEW_MAX_SIDE = 360
SIGLIP_MODEL_ID = os.getenv("RECOGNITION_MODEL_ID", "google/siglip-base-patch16-224")
SIGLIP_DEVICE = os.getenv("RECOGNITION_MODEL_DEVICE", "cpu")
SIGLIP_CACHE_DIR = os.getenv("RECOGNITION_MODEL_CACHE_DIR") or None
SIGLIP_TORCH_THREADS = max(int(os.getenv("RECOGNITION_TORCH_THREADS", "2")), 1)

_model_warmup_error: str | None = None


class SiglipImageEncoder:
    def __init__(self, model_id: str, device: str = "cpu", cache_dir: str | None = None) -> None:
        import torch
        from transformers import AutoModel, AutoProcessor

        if device != "cpu":
            raise RuntimeError("Only CPU inference is supported in the current deployment.")

        torch.set_num_threads(SIGLIP_TORCH_THREADS)
        torch.set_num_interop_threads(1)

        self.torch = torch
        self.model_id = model_id
        self.device = device
        self.processor = AutoProcessor.from_pretrained(model_id, cache_dir=cache_dir)
        self.model = AutoModel.from_pretrained(model_id, cache_dir=cache_dir)
        self.model.eval()
        self.model.to(device)

        self.embedding_dimension = self._resolve_embedding_dimension()

    def _resolve_embedding_dimension(self) -> int:
        if hasattr(self.model, "config") and hasattr(self.model.config, "projection_size"):
            return int(self.model.config.projection_size)

        if hasattr(self.model, "config") and hasattr(self.model.config, "hidden_size"):
            return int(self.model.config.hidden_size)

        return 0

    def encode(self, image: Image.Image) -> list[float]:
        inputs = self.processor(images=image, return_tensors="pt")
        inputs = {key: value.to(self.device) for key, value in inputs.items()}

        with self.torch.inference_mode():
            features = self.model.get_image_features(**inputs)
            features = self.torch.nn.functional.normalize(features, dim=-1)

        vector = features[0].detach().cpu().numpy().astype(np.float32)
        return [round(float(value), 6) for value in vector.tolist()]


def get_siglip_encoder() -> SiglipImageEncoder:
    if not hasattr(get_siglip_encoder, "_instance"):
        setattr(
            get_siglip_encoder,
            "_instance",
            SiglipImageEncoder(
                model_id=SIGLIP_MODEL_ID,
                device=SIGLIP_DEVICE,
                cache_dir=SIGLIP_CACHE_DIR,
            ),
        )

    return getattr(get_siglip_encoder, "_instance")


def load_image_bytes(raw: bytes) -> tuple[np.ndarray, Image.Image]:
    nparr = np.frombuffer(raw, np.uint8)
    image_cv = cv2.imdecode(nparr, cv2.IMREAD_COLOR)
    if image_cv is None:
        raise HTTPException(status_code=422, detail="Unable to decode image.")

    try:
        image_pil = Image.open(BytesIO(raw)).convert("RGB")
    except Exception as exc:  # pragma: no cover - FastAPI runtime guard
        raise HTTPException(status_code=422, detail="Unable to read image.") from exc

    return image_cv, image_pil


def cv_to_pil(image_cv: np.ndarray) -> Image.Image:
    rgb = cv2.cvtColor(image_cv, cv2.COLOR_BGR2RGB)
    return Image.fromarray(rgb)


def detect_qr_payloads(image_cv: np.ndarray) -> list[str]:
    detector = cv2.QRCodeDetector()
    found: list[str] = []

    try:
        ok, decoded_info, _, _ = detector.detectAndDecodeMulti(image_cv)
        if ok:
            found.extend([value.strip() for value in decoded_info if isinstance(value, str) and value.strip()])
    except Exception:
        found = []

    if found:
        return list(dict.fromkeys(found))

    try:
        single, _, _ = detector.detectAndDecode(image_cv)
        if isinstance(single, str) and single.strip():
            return [single.strip()]
    except Exception:
        return []

    return []


def order_quad_points(points: np.ndarray) -> np.ndarray:
    rect = np.zeros((4, 2), dtype=np.float32)
    sums = points.sum(axis=1)
    diffs = np.diff(points, axis=1)

    rect[0] = points[np.argmin(sums)]
    rect[2] = points[np.argmax(sums)]
    rect[1] = points[np.argmin(diffs)]
    rect[3] = points[np.argmax(diffs)]
    return rect


def four_point_transform(image_cv: np.ndarray, points: np.ndarray) -> np.ndarray:
    rect = order_quad_points(points.astype(np.float32))
    top_left, top_right, bottom_right, bottom_left = rect

    width_top = np.linalg.norm(top_right - top_left)
    width_bottom = np.linalg.norm(bottom_right - bottom_left)
    max_width = max(int(round(width_top)), int(round(width_bottom)))

    height_right = np.linalg.norm(bottom_right - top_right)
    height_left = np.linalg.norm(bottom_left - top_left)
    max_height = max(int(round(height_right)), int(round(height_left)))

    max_width = max(max_width, 32)
    max_height = max(max_height, 32)

    destination = np.array(
        [
            [0, 0],
            [max_width - 1, 0],
            [max_width - 1, max_height - 1],
            [0, max_height - 1],
        ],
        dtype=np.float32,
    )

    matrix = cv2.getPerspectiveTransform(rect, destination)
    return cv2.warpPerspective(
        image_cv,
        matrix,
        (max_width, max_height),
        flags=cv2.INTER_LINEAR,
        borderMode=cv2.BORDER_REPLICATE,
    )


def resize_for_processing(image_cv: np.ndarray, max_side: int = MAX_PROCESSING_SIDE) -> tuple[np.ndarray, float]:
    height, width = image_cv.shape[:2]
    longest_side = max(height, width)
    if longest_side <= max_side:
        return image_cv, 1.0

    scale = max_side / float(longest_side)
    resized = cv2.resize(
        image_cv,
        (max(int(round(width * scale)), 1), max(int(round(height * scale)), 1)),
        interpolation=cv2.INTER_AREA,
    )
    return resized, 1.0 / scale


def preprocess_variants(image_cv: np.ndarray) -> list[np.ndarray]:
    grayscale = cv2.cvtColor(image_cv, cv2.COLOR_BGR2GRAY)
    blurred = cv2.GaussianBlur(grayscale, (5, 5), 0)

    edge_map = cv2.Canny(blurred, 50, 150)
    edge_map = cv2.dilate(edge_map, np.ones((3, 3), np.uint8), iterations=1)
    edge_map = cv2.morphologyEx(edge_map, cv2.MORPH_CLOSE, np.ones((5, 5), np.uint8), iterations=2)

    adaptive = cv2.adaptiveThreshold(
        blurred,
        255,
        cv2.ADAPTIVE_THRESH_GAUSSIAN_C,
        cv2.THRESH_BINARY,
        31,
        6,
    )
    adaptive = cv2.bitwise_not(adaptive)
    adaptive = cv2.morphologyEx(adaptive, cv2.MORPH_CLOSE, np.ones((7, 7), np.uint8), iterations=2)
    adaptive = cv2.morphologyEx(adaptive, cv2.MORPH_OPEN, np.ones((3, 3), np.uint8), iterations=1)

    otsu = cv2.threshold(blurred, 0, 255, cv2.THRESH_BINARY + cv2.THRESH_OTSU)[1]
    otsu = cv2.bitwise_not(otsu)
    otsu = cv2.morphologyEx(otsu, cv2.MORPH_CLOSE, np.ones((7, 7), np.uint8), iterations=2)

    return [edge_map, adaptive, otsu]


def contour_to_quad(contour: np.ndarray) -> np.ndarray | None:
    perimeter = cv2.arcLength(contour, True)
    if perimeter <= 0:
        return None

    for epsilon_ratio in (0.015, 0.02, 0.03, 0.04):
        approx = cv2.approxPolyDP(contour, epsilon_ratio * perimeter, True)
        if len(approx) == 4 and cv2.isContourConvex(approx):
            return approx.reshape(4, 2).astype(np.float32)

    rect = cv2.minAreaRect(contour)
    width, height = rect[1]
    if min(width, height) < MIN_SIDE_LENGTH:
        return None

    return cv2.boxPoints(rect).astype(np.float32)


def score_quad(points: np.ndarray, contour_area: float, image_shape: tuple[int, int]) -> float:
    height, width = image_shape
    image_area = float(max(height * width, 1))
    quad_area = float(cv2.contourArea(points.reshape(-1, 1, 2)))
    if quad_area <= 0:
        return -1.0

    rect = cv2.minAreaRect(points.astype(np.float32))
    rect_width, rect_height = rect[1]
    if min(rect_width, rect_height) < MIN_SIDE_LENGTH:
        return -1.0

    rect_area = max(rect_width * rect_height, 1.0)
    fill_ratio = contour_area / rect_area
    if fill_ratio < MIN_FILL_RATIO:
        return -1.0

    area_ratio = quad_area / image_area
    if area_ratio < MIN_QUAD_AREA_RATIO:
        return -1.0

    center = points.mean(axis=0)
    normalized_center_distance = np.linalg.norm(
        np.array([(center[0] - (width / 2)) / max(width, 1), (center[1] - (height / 2)) / max(height, 1)])
    )
    center_score = max(0.0, 1.0 - normalized_center_distance * 1.6)

    side_lengths = [
        np.linalg.norm(points[0] - points[1]),
        np.linalg.norm(points[1] - points[2]),
        np.linalg.norm(points[2] - points[3]),
        np.linalg.norm(points[3] - points[0]),
    ]
    shortest_side = min(side_lengths)
    longest_side = max(side_lengths)
    if shortest_side < MIN_SIDE_LENGTH or longest_side <= 0:
        return -1.0

    aspect = longest_side / max(shortest_side, 1.0)
    aspect_score = max(0.0, 1.0 - max(0.0, aspect - 2.2) * 0.2)

    return (
        area_ratio * 0.45
        + fill_ratio * 0.30
        + center_score * 0.15
        + aspect_score * 0.10
    )


def detect_best_quad(image_cv: np.ndarray) -> np.ndarray | None:
    best_points: np.ndarray | None = None
    best_score = -1.0

    for mask in preprocess_variants(image_cv):
        contours, _ = cv2.findContours(mask, cv2.RETR_LIST, cv2.CHAIN_APPROX_SIMPLE)
        for contour in contours:
            contour_area = float(cv2.contourArea(contour))
            if contour_area <= 0:
                continue

            quad = contour_to_quad(contour)
            if quad is None:
                continue

            score = score_quad(quad, contour_area, image_cv.shape[:2])
            if score > best_score:
                best_score = score
                best_points = quad

    return best_points


def detect_best_rect_crop(image_cv: np.ndarray) -> np.ndarray | None:
    grayscale = cv2.cvtColor(image_cv, cv2.COLOR_BGR2GRAY)
    blurred = cv2.GaussianBlur(grayscale, (5, 5), 0)
    edge_map = cv2.Canny(blurred, 40, 120)
    edge_map = cv2.dilate(edge_map, np.ones((5, 5), np.uint8), iterations=2)
    edge_map = cv2.morphologyEx(edge_map, cv2.MORPH_CLOSE, np.ones((9, 9), np.uint8), iterations=2)

    contours, _ = cv2.findContours(edge_map, cv2.RETR_EXTERNAL, cv2.CHAIN_APPROX_SIMPLE)
    if not contours:
        return None

    image_area = float(image_cv.shape[0] * image_cv.shape[1])
    best_box: np.ndarray | None = None
    best_score = -1.0

    for contour in contours:
        rect = cv2.minAreaRect(contour)
        width, height = rect[1]
        if min(width, height) < MIN_SIDE_LENGTH:
            continue

        box = cv2.boxPoints(rect).astype(np.float32)
        area = float(width * height)
        area_ratio = area / max(image_area, 1.0)
        if area_ratio < 0.1:
            continue

        score = area_ratio
        if score > best_score:
            best_score = score
            best_box = box

    return best_box


def trim_rectified_borders(image_cv: np.ndarray) -> np.ndarray:
    if image_cv.size == 0:
        return image_cv

    grayscale = cv2.cvtColor(image_cv, cv2.COLOR_BGR2GRAY)
    blurred = cv2.GaussianBlur(grayscale, (5, 5), 0)
    edges = cv2.Canny(blurred, 30, 120)
    edges = cv2.dilate(edges, np.ones((3, 3), np.uint8), iterations=1)

    points = cv2.findNonZero(edges)
    if points is None:
        return image_cv

    x, y, width, height = cv2.boundingRect(points)
    if width <= 0 or height <= 0:
        return image_cv

    image_height, image_width = image_cv.shape[:2]
    x = max(x - 6, 0)
    y = max(y - 6, 0)
    width = min(width + 12, image_width - x)
    height = min(height + 12, image_height - y)

    if width < image_width * 0.45 or height < image_height * 0.45:
        return image_cv

    return image_cv[y : y + height, x : x + width]


def estimate_border_background(image_cv: np.ndarray) -> np.ndarray:
    height, width = image_cv.shape[:2]
    inset_y = max(int(height * 0.08), 8)
    inset_x = max(int(width * 0.08), 8)

    samples = [
        image_cv[:inset_y, :, :].reshape(-1, 3),
        image_cv[height - inset_y :, :, :].reshape(-1, 3),
        image_cv[:, :inset_x, :].reshape(-1, 3),
        image_cv[:, width - inset_x :, :].reshape(-1, 3),
    ]
    stacked = np.concatenate(samples, axis=0)
    return np.median(stacked, axis=0).astype(np.float32)


def crop_primary_content_region(image_cv: np.ndarray) -> np.ndarray:
    if image_cv.size == 0:
        return image_cv

    image_height, image_width = image_cv.shape[:2]
    if image_height < 80 or image_width < 80:
        return image_cv

    background = estimate_border_background(image_cv)
    color_distance = np.linalg.norm(image_cv.astype(np.float32) - background, axis=2)
    color_mask = (color_distance > 24).astype(np.uint8) * 255

    grayscale = cv2.cvtColor(image_cv, cv2.COLOR_BGR2GRAY)
    gradient_x = cv2.Sobel(grayscale, cv2.CV_32F, 1, 0, ksize=3)
    gradient_y = cv2.Sobel(grayscale, cv2.CV_32F, 0, 1, ksize=3)
    gradient = cv2.magnitude(gradient_x, gradient_y)
    gradient = cv2.normalize(gradient, None, 0, 255, cv2.NORM_MINMAX).astype(np.uint8)
    gradient_mask = (gradient > 28).astype(np.uint8) * 255

    mask = cv2.bitwise_or(color_mask, gradient_mask)
    mask = cv2.morphologyEx(mask, cv2.MORPH_CLOSE, np.ones((9, 9), np.uint8), iterations=2)
    mask = cv2.morphologyEx(mask, cv2.MORPH_OPEN, np.ones((5, 5), np.uint8), iterations=1)

    contours, _ = cv2.findContours(mask, cv2.RETR_EXTERNAL, cv2.CHAIN_APPROX_SIMPLE)
    if not contours:
        return image_cv

    image_area = float(image_width * image_height)
    best_box: tuple[int, int, int, int] | None = None
    best_score = -1.0

    for contour in contours:
        x, y, width, height = cv2.boundingRect(contour)
        if width < image_width * 0.25 or height < image_height * 0.25:
            continue

        area_ratio = (width * height) / max(image_area, 1.0)
        if area_ratio < 0.18:
            continue

        center_x = x + (width / 2)
        center_y = y + (height / 2)
        center_distance = np.linalg.norm(
            np.array(
                [
                    (center_x - (image_width / 2)) / max(image_width, 1),
                    (center_y - (image_height / 2)) / max(image_height, 1),
                ]
            )
        )
        center_score = max(0.0, 1.0 - center_distance * 1.4)

        aspect = max(width / max(height, 1), height / max(width, 1))
        aspect_score = max(0.0, 1.0 - max(0.0, aspect - 1.8) * 0.22)

        top_bias = max(0.0, 1.0 - (y / max(image_height, 1)))
        score = area_ratio * 0.55 + center_score * 0.25 + aspect_score * 0.10 + top_bias * 0.10

        if score > best_score:
            best_score = score
            best_box = (x, y, width, height)

    if best_box is None:
        return image_cv

    x, y, width, height = best_box
    padding_x = max(int(width * 0.03), 6)
    padding_y = max(int(height * 0.03), 6)
    x = max(x - padding_x, 0)
    y = max(y - padding_y, 0)
    width = min(width + padding_x * 2, image_width - x)
    height = min(height + padding_y * 2, image_height - y)

    if width < image_width * 0.35 or height < image_height * 0.35:
        return image_cv

    return image_cv[y : y + height, x : x + width]


def normalize_photo(image_cv: np.ndarray) -> tuple[np.ndarray, bool, str]:
    resized, inverse_scale = resize_for_processing(image_cv)

    quad = detect_best_quad(resized)
    if quad is not None:
        warped = four_point_transform(image_cv, quad * inverse_scale)
        trimmed = crop_primary_content_region(trim_rectified_borders(warped))
        return trimmed, True, "quad_warp"

    rect_crop = detect_best_rect_crop(resized)
    if rect_crop is not None:
        warped = four_point_transform(image_cv, rect_crop * inverse_scale)
        trimmed = crop_primary_content_region(trim_rectified_borders(warped))
        return trimmed, False, "best_rect_crop"

    return image_cv, False, "original_fallback"


def normalize_image(image: Image.Image) -> Image.Image:
    normalized = ImageOps.exif_transpose(image)
    return normalized.convert("L")


def average_hash(image: Image.Image, hash_size: int = 8) -> str:
    grayscale = normalize_image(image)
    resized = grayscale.resize((hash_size, hash_size), Image.Resampling.LANCZOS)
    pixels = np.asarray(resized, dtype=np.float32)
    mean = pixels.mean()
    bits = pixels > mean
    flattened = bits.flatten()
    chars: list[str] = []

    for offset in range(0, len(flattened), 4):
        chunk = flattened[offset : offset + 4]
        value = 0
        for bit in chunk:
            value = (value << 1) | int(bool(bit))
        chars.append(f"{value:x}")

    return "".join(chars)


def build_embedding(image: Image.Image) -> tuple[list[float], str, int]:
    encoder = get_siglip_encoder()
    rgb_image = ImageOps.exif_transpose(image).convert("RGB")
    embedding = encoder.encode(rgb_image)

    return embedding, encoder.model_id, encoder.embedding_dimension


def build_preview_data_url(image: Image.Image, max_side: int = PREVIEW_MAX_SIDE) -> str:
    preview = image.copy()
    preview.thumbnail((max_side, max_side), Image.Resampling.LANCZOS)

    buffer = BytesIO()
    preview.save(buffer, format="JPEG", quality=72)
    encoded = base64.b64encode(buffer.getvalue()).decode("ascii")
    return f"data:image/jpeg;base64,{encoded}"


@app.on_event("startup")
def warmup_model() -> None:
    global _model_warmup_error

    try:
        get_siglip_encoder()
        _model_warmup_error = None
    except Exception as exc:  # pragma: no cover - runtime bootstrap guard
        _model_warmup_error = str(exc)


@app.get("/health")
def health() -> dict[str, str]:
    if _model_warmup_error is not None:
        raise HTTPException(status_code=503, detail=f"Recognition model unavailable: {_model_warmup_error}")

    return {"status": "healthy"}


@app.post("/extract")
async def extract(file: UploadFile = File(...)) -> dict[str, Any]:
    raw = await file.read()
    if not raw:
        raise HTTPException(status_code=422, detail="Empty file.")

    image_cv, image_pil = load_image_bytes(raw)
    normalized_cv, photo_detected, normalization_mode = normalize_photo(image_cv)
    normalized_pil = cv_to_pil(normalized_cv)
    image_embedding, embedding_model, embedding_dimension = build_embedding(normalized_pil)

    return {
        "qr_payloads": detect_qr_payloads(image_cv),
        "image_fingerprint": average_hash(normalized_pil),
        "image_embedding": image_embedding,
        "embedding_model": embedding_model,
        "embedding_dimension": embedding_dimension,
        "width": int(image_pil.width),
        "height": int(image_pil.height),
        "normalized_width": int(normalized_pil.width),
        "normalized_height": int(normalized_pil.height),
        "photo_detected": photo_detected,
        "normalization_mode": normalization_mode,
        "normalized_preview_data_url": build_preview_data_url(normalized_pil),
    }
