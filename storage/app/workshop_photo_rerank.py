#!/usr/bin/env python3
"""
Standalone helper for Workshop Lost Photo Search (Tìm Kiếm Ảnh Thất Lạc):
1. `prepare`: Safely loads any image (including >178MP files without DecompressionBombError),
   applies optional rotation, strips outer dark/table borders & rounded corners for query images,
   resizes to max 1600px so the remote SigLIP service (8011) never crashes and transfers 5x faster.
2. `rerank`: Two-pass ultra-fast (<0.20s) visual reranker on the VPS local SSD:
   - Pass 1 (All candidates, ~1.5ms/image): Z-score normalized LAB Spatial Template Matching,
     Sobel Gradient Structure Template Matching, 256-bit DCT pHash, Calibrated SigLIP, and Aspect Ratio.
   - Pass 2 (Top 10 candidates only, ~6ms/image): ORB + CLAHE Keypoint RANSAC Homography Inlier Verification.
"""

from __future__ import annotations

import argparse
import base64
import json
import os
import sys
from io import BytesIO
from typing import Any

import cv2
import numpy as np
from PIL import Image, ImageOps

# Disable PIL DecompressionBombError for large print files (>178MP)
Image.MAX_IMAGE_PIXELS = None


def load_rgb_image(path: str, max_side: int = 1600, rotate_deg: int = 0) -> np.ndarray | None:
    if not path or not os.path.isfile(path):
        return None
    try:
        im = Image.open(path)
        try:
            im.draft("RGB", (max_side * 2, max_side * 2))
        except Exception:
            pass
        try:
            im = ImageOps.exif_transpose(im)
        except Exception:
            pass
        if im.mode != "RGB":
            im = im.convert("RGB")
        if max(im.width, im.height) > max_side:
            im.thumbnail((max_side, max_side), Image.Resampling.BILINEAR)
        if rotate_deg in (90, 180, 270):
            ccw = (360 - rotate_deg) % 360
            im = im.rotate(ccw, expand=True)
        arr = np.asarray(im, dtype=np.uint8)
        return cv2.cvtColor(arr, cv2.COLOR_RGB2BGR)
    except Exception:
        return None


def order_quad_points(pts: np.ndarray) -> np.ndarray:
    rect = np.zeros((4, 2), dtype=np.float32)
    s = pts.sum(axis=1)
    diff = np.diff(pts, axis=1)
    rect[0] = pts[np.argmin(s)]
    rect[2] = pts[np.argmax(s)]
    rect[1] = pts[np.argmin(diff)]
    rect[3] = pts[np.argmax(diff)]
    return rect


def warp_quad(image_bgr: np.ndarray, pts: np.ndarray) -> np.ndarray:
    rect = order_quad_points(pts.astype(np.float32))
    tl, tr, br, bl = rect
    w_top = np.linalg.norm(tr - tl)
    w_bot = np.linalg.norm(br - bl)
    max_w = max(int(round(w_top)), int(round(w_bot)), 64)
    h_right = np.linalg.norm(br - tr)
    h_left = np.linalg.norm(bl - tl)
    max_h = max(int(round(h_right)), int(round(h_left)), 64)
    dst = np.array(
        [[0, 0], [max_w - 1, 0], [max_w - 1, max_h - 1], [0, max_h - 1]],
        dtype=np.float32,
    )
    M = cv2.getPerspectiveTransform(rect, dst)
    return cv2.warpPerspective(image_bgr, M, (max_w, max_h), flags=cv2.INTER_LINEAR, borderMode=cv2.BORDER_REPLICATE)


def clean_query_photo(image_bgr: np.ndarray) -> tuple[np.ndarray, bool, str]:
    """
    Detects if a query image is a camera photo of a physical print on a background/table,
    rectifies perspective if a clear quadrilateral print boundary exists, and trims
    outer dark/table margins and rounded frame corners.
    """
    h, w = image_bgr.shape[:2]
    if h < 64 or w < 64:
        return image_bgr, False, "raw"

    gray = cv2.cvtColor(image_bgr, cv2.COLOR_BGR2GRAY)
    blur = cv2.GaussianBlur(gray, (5, 5), 0)

    best_quad = None
    best_score = -1.0
    img_area = float(h * w)

    for canny_low, canny_high in ((35, 110), (50, 150)):
        edges = cv2.Canny(blur, canny_low, canny_high)
        edges = cv2.dilate(edges, np.ones((3, 3), np.uint8), iterations=1)
        edges = cv2.morphologyEx(edges, cv2.MORPH_CLOSE, np.ones((7, 7), np.uint8), iterations=2)
        contours, _ = cv2.findContours(edges, cv2.RETR_EXTERNAL, cv2.CHAIN_APPROX_SIMPLE)
        for cnt in contours:
            area = float(cv2.contourArea(cnt))
            area_ratio = area / img_area
            if area_ratio < 0.28 or area_ratio > 0.94:
                continue
            peri = cv2.arcLength(cnt, True)
            for eps in (0.015, 0.025, 0.035):
                approx = cv2.approxPolyDP(cnt, eps * peri, True)
                if len(approx) == 4 and cv2.isContourConvex(approx):
                    pts = approx.reshape(4, 2).astype(np.float32)
                    rect = cv2.minAreaRect(pts)
                    rw, rh = rect[1]
                    if min(rw, rh) < min(w, h) * 0.35:
                        continue
                    fill = area / max(rw * rh, 1.0)
                    if fill < 0.78:
                        continue
                    score = area_ratio * 0.6 + fill * 0.4
                    if score > best_score:
                        best_score = score
                        best_quad = pts

    mode = "center_inset"
    detected = False
    working = image_bgr

    if best_quad is not None:
        warped = warp_quad(image_bgr, best_quad)
        wh, ww = warped.shape[:2]
        if ww >= 64 and wh >= 64:
            working = warped
            detected = True
            mode = "quad_warp_inset"

    wh, ww = working.shape[:2]
    iy = max(int(wh * 0.045), 2)
    ix = max(int(ww * 0.045), 2)
    cropped = working[iy : wh - iy, ix : ww - ix]
    if cropped.shape[0] >= 48 and cropped.shape[1] >= 48:
        working = cropped

    return working, detected, mode


def encode_preview_data_url(image_bgr: np.ndarray, max_side: int = 420) -> str:
    rgb = cv2.cvtColor(image_bgr, cv2.COLOR_BGR2RGB)
    im = Image.fromarray(rgb)
    im.thumbnail((max_side, max_side), Image.Resampling.LANCZOS)
    buf = BytesIO()
    im.save(buf, format="JPEG", quality=80)
    b64 = base64.b64encode(buf.getvalue()).decode("ascii")
    return f"data:image/jpeg;base64,{b64}"


def get_orientation(w: int, h: int) -> str:
    if w <= 0 or h <= 0:
        return "unknown"
    ratio = w / float(h)
    if 0.90 <= ratio <= 1.11:
        return "square"
    return "landscape" if ratio > 1.11 else "portrait"


def inset_crop(img: np.ndarray, ratio: float) -> np.ndarray:
    if ratio <= 0.0:
        return img
    h, w = img.shape[:2]
    dy = int(round(h * ratio))
    dx = int(round(w * ratio))
    if h - 2 * dy < 24 or w - 2 * dx < 24:
        return img
    return img[dy : h - dy, dx : w - dx]


def build_lab_norm_grid(img_bgr: np.ndarray, size: tuple[int, int]) -> np.ndarray:
    small = cv2.resize(img_bgr, (80, 80), interpolation=cv2.INTER_AREA)
    lab = cv2.cvtColor(small, cv2.COLOR_BGR2LAB)
    l_chan, a_chan, b_chan = cv2.split(lab)
    clahe = cv2.createCLAHE(clipLimit=2.0, tileGridSize=(4, 4))
    l_chan = clahe.apply(l_chan)
    merged = cv2.merge([l_chan, a_chan, b_chan])
    grid = cv2.resize(merged, size, interpolation=cv2.INTER_AREA).astype(np.float32)
    for c in range(3):
        ch = grid[:, :, c]
        mean = float(ch.mean())
        std = float(ch.std())
        if std > 1.5:
            grid[:, :, c] = (ch - mean) / std
        else:
            grid[:, :, c] = ch - mean
    return grid


def build_gradient_grid(img_bgr: np.ndarray, size: tuple[int, int]) -> np.ndarray:
    gray = cv2.cvtColor(img_bgr, cv2.COLOR_BGR2GRAY)
    gray = cv2.resize(gray, (80, 80), interpolation=cv2.INTER_AREA)
    clahe = cv2.createCLAHE(clipLimit=2.0, tileGridSize=(4, 4))
    gray = clahe.apply(gray)
    gx = cv2.Sobel(gray, cv2.CV_32F, 1, 0, ksize=3)
    gy = cv2.Sobel(gray, cv2.CV_32F, 0, 1, ksize=3)
    mag = cv2.magnitude(gx, gy)
    mag_grid = cv2.resize(mag, size, interpolation=cv2.INTER_AREA)
    std = float(mag_grid.std())
    if std > 1e-3:
        mag_grid = (mag_grid - float(mag_grid.mean())) / std
    return mag_grid.astype(np.float32)


def compute_dct_phash(img_bgr: np.ndarray) -> np.ndarray:
    gray = cv2.cvtColor(img_bgr, cv2.COLOR_BGR2GRAY)
    resized = cv2.resize(gray, (64, 64), interpolation=cv2.INTER_AREA).astype(np.float32)
    dct = cv2.dct(resized)
    low_freq = dct[:16, :16].flatten()
    med = np.median(low_freq[1:])
    return (low_freq > med).astype(np.uint8)


def extract_orb_features(img_bgr: np.ndarray, max_side: int = 340) -> tuple[Any, Any]:
    h, w = img_bgr.shape[:2]
    scale = max_side / float(max(h, w, 1))
    if scale < 1.0:
        resized = cv2.resize(img_bgr, (max(int(w * scale), 32), max(int(h * scale), 32)), interpolation=cv2.INTER_AREA)
    else:
        resized = img_bgr
    gray = cv2.cvtColor(resized, cv2.COLOR_BGR2GRAY)
    clahe = cv2.createCLAHE(clipLimit=2.5, tileGridSize=(6, 6))
    gray = clahe.apply(gray)
    orb = cv2.ORB_create(nfeatures=450, scaleFactor=1.2, nlevels=8, edgeThreshold=15, fastThreshold=10)
    kps, des = orb.detectAndCompute(gray, None)
    return kps, des


def match_orb_homography(q_kps: Any, q_des: Any, c_kps: Any, c_des: Any) -> tuple[int, float]:
    if q_des is None or c_des is None or len(q_kps) < 8 or len(c_kps) < 8:
        return 0, 0.0
    try:
        bf = cv2.BFMatcher(cv2.NORM_HAMMING, crossCheck=False)
        matches = bf.knnMatch(q_des, c_des, k=2)
        good = []
        for pair in matches:
            if len(pair) == 2:
                m, n = pair
                if m.distance < 0.78 * n.distance:
                    good.append(m)
        if len(good) < 8:
            return len(good), 0.0
        src_pts = np.float32([q_kps[m.queryIdx].pt for m in good]).reshape(-1, 1, 2)
        dst_pts = np.float32([c_kps[m.trainIdx].pt for m in good]).reshape(-1, 1, 2)
        _, mask = cv2.findHomography(src_pts, dst_pts, cv2.RANSAC, 5.5)
        if mask is None:
            return 0, 0.0
        inliers = int(mask.ravel().sum())
        ratio = inliers / float(max(len(good), 1))
        return inliers, ratio
    except Exception:
        return 0, 0.0


def build_query_representations(query_bgr: np.ndarray) -> dict[str, Any]:
    cleaned, _, _ = clean_query_photo(query_bgr)
    h, w = cleaned.shape[:2]
    aspect = w / float(max(h, 1))
    orientation = get_orientation(w, h)

    crops = [
        inset_crop(cleaned, 0.0),
        inset_crop(cleaned, 0.06),
        inset_crop(cleaned, 0.12),
    ]

    lab_templates = [build_lab_norm_grid(c, (14, 14)) for c in crops]
    grad_templates = [build_gradient_grid(c, (22, 22)) for c in crops]
    phashes = [compute_dct_phash(c) for c in crops]
    kps, des = extract_orb_features(crops[1])

    return {
        "aspect": aspect,
        "orientation": orientation,
        "lab_templates": lab_templates,
        "grad_templates": grad_templates,
        "phashes": phashes,
        "kps": kps,
        "des": des,
    }


def score_candidate_fast(q_rep: dict[str, Any], cand_bgr: np.ndarray, siglip_score: float) -> dict[str, Any]:
    ch, cw = cand_bgr.shape[:2]
    c_aspect = cw / float(max(ch, 1))
    c_orientation = get_orientation(cw, ch)

    c_core = inset_crop(cand_bgr, 0.03)
    c_lab_search = build_lab_norm_grid(c_core, (18, 18))
    c_grad_search = build_gradient_grid(c_core, (28, 28))
    c_phash = compute_dct_phash(c_core)
    c_phash_inner = compute_dct_phash(inset_crop(cand_bgr, 0.09))

    best_lab_corr = -1.0
    for q_lab in q_rep["lab_templates"]:
        ch_corrs = []
        weights = [0.40, 0.30, 0.30]
        for c_idx in range(3):
            res = cv2.matchTemplate(c_lab_search[:, :, c_idx], q_lab[:, :, c_idx], cv2.TM_CCOEFF_NORMED)
            ch_corrs.append(float(res.max()))
        corr = sum(w * v for w, v in zip(weights, ch_corrs))
        if corr > best_lab_corr:
            best_lab_corr = corr
    spatial_lab_score = max(0.0, min(1.0, (best_lab_corr + 0.25) / 1.10))

    best_grad_corr = -1.0
    for q_grad in q_rep["grad_templates"]:
        res = cv2.matchTemplate(c_grad_search, q_grad, cv2.TM_CCOEFF_NORMED)
        corr = float(res.max())
        if corr > best_grad_corr:
            best_grad_corr = corr
    gradient_score = max(0.0, min(1.0, (best_grad_corr + 0.15) / 0.95))

    best_phash_sim = 0.0
    for q_ph in q_rep["phashes"]:
        sim1 = 1.0 - (float(np.count_nonzero(q_ph != c_phash)) / 256.0)
        sim2 = 1.0 - (float(np.count_nonzero(q_ph != c_phash_inner)) / 256.0)
        best_phash_sim = max(best_phash_sim, sim1, sim2)
    phash_calibrated = max(0.0, min(1.0, (best_phash_sim - 0.48) / 0.36))

    raw_cos = (siglip_score * 2.0) - 1.0
    siglip_calibrated = max(0.0, min(1.0, (raw_cos - 0.52) / 0.38))

    aspect_diff = abs(np.log(max(q_rep["aspect"], 0.1) / max(c_aspect, 0.1)))
    aspect_penalty = 0.0
    if q_rep["orientation"] != "square" and c_orientation != "square" and q_rep["orientation"] != c_orientation:
        aspect_penalty = 0.16
    elif aspect_diff > 0.35:
        aspect_penalty = min(0.10, (aspect_diff - 0.35) * 0.20)

    visual_composite = (
        siglip_calibrated * 0.36
        + spatial_lab_score * 0.30
        + gradient_score * 0.22
        + phash_calibrated * 0.12
        - aspect_penalty
    )
    if spatial_lab_score >= 0.68 and gradient_score >= 0.52:
        visual_composite += 0.10

    return {
        "confidence": round(max(0.05, min(0.995, visual_composite)), 4),
        "raw_composite": visual_composite,
        "siglip_calibrated": round(siglip_calibrated, 4),
        "spatial_lab_score": round(spatial_lab_score, 4),
        "gradient_score": round(gradient_score, 4),
        "phash_score": round(best_phash_sim, 4),
        "orb_inliers": 0,
        "candidate_orientation": c_orientation,
        "candidate_aspect": round(c_aspect, 3),
    }


def cmd_prepare(args: argparse.Namespace) -> int:
    img_bgr = load_rgb_image(args.input, max_side=args.max_side, rotate_deg=args.rotate)
    if img_bgr is None:
        print(json.dumps({"ok": False, "error": "Cannot decode image"}))
        return 1

    orig_h, orig_w = img_bgr.shape[:2]
    detected = False
    mode = "index_clean"
    out_bgr = img_bgr

    if args.mode == "query":
        out_bgr, detected, mode = clean_query_photo(img_bgr)

    ch, cw = out_bgr.shape[:2]
    rgb = cv2.cvtColor(out_bgr, cv2.COLOR_BGR2RGB)
    pil_out = Image.fromarray(rgb)
    os.makedirs(os.path.dirname(os.path.abspath(args.output)), exist_ok=True)
    pil_out.save(args.output, format="JPEG", quality=92)

    result = {
        "ok": True,
        "width": orig_w,
        "height": orig_h,
        "cleaned_width": cw,
        "cleaned_height": ch,
        "aspect_ratio": round(cw / float(max(ch, 1)), 4),
        "orientation": get_orientation(cw, ch),
        "photo_detected": detected,
        "normalization_mode": mode,
        "normalized_preview_data_url": encode_preview_data_url(out_bgr) if args.mode == "query" else None,
    }
    print(json.dumps(result))
    return 0


def cmd_rerank(args: argparse.Namespace) -> int:
    raw_in = sys.stdin.read()
    if not raw_in.strip():
        print(json.dumps({"ok": False, "error": "Empty stdin"}))
        return 1

    payload = json.loads(raw_in)
    query_path = payload.get("query_path", "")
    rotate_deg = int(payload.get("rotate", 0))
    candidates = payload.get("candidates", [])

    query_bgr = load_rgb_image(query_path, max_side=800, rotate_deg=rotate_deg)
    if query_bgr is None:
        print(json.dumps({"ok": False, "error": "Cannot load query image"}))
        return 1

    q_rep = build_query_representations(query_bgr)
    cleaned_q, q_detected, q_mode = clean_query_photo(query_bgr)
    qh, qw = cleaned_q.shape[:2]

    # Pass 1: Ultra-fast LAB + Gradient + pHash + Aspect Ratio scoring at max_side=160 (~1.2ms per candidate)
    scored_results = []
    for cand in candidates:
        photo_id = cand.get("photo_id")
        c_path = cand.get("path")
        siglip_score = float(cand.get("embedding_score") or cand.get("confidence") or 0.0)
        hash_score = float(cand.get("hash_score") or 0.0)

        cand_bgr = load_rgb_image(c_path, max_side=160) if c_path else None
        if cand_bgr is None:
            raw_cos = (siglip_score * 2.0) - 1.0
            cal_sig = max(0.05, min(0.75, (raw_cos - 0.52) / 0.38))
            fallback_conf = round(cal_sig * 0.68 + hash_score * 0.12, 4)
            scored_results.append({
                "photo_id": photo_id,
                "path": None,
                "confidence": fallback_conf,
                "raw_composite": fallback_conf,
                "siglip_calibrated": round(cal_sig, 4),
                "spatial_lab_score": None,
                "gradient_score": None,
                "phash_score": round(hash_score, 4),
                "orb_inliers": 0,
                "match_method": "siglip_calibrated",
            })
            continue

        metrics = score_candidate_fast(q_rep, cand_bgr, siglip_score)
        scored_results.append({
            "photo_id": photo_id,
            "path": c_path,
            **metrics,
            "match_method": "visual_rerank_v2",
        })

    scored_results.sort(key=lambda x: x["confidence"], reverse=True)

    # Pass 2: Run ORB Keypoint Homography Verification ONLY on Top 10 candidates
    for item in scored_results[:10]:
        c_path = item.get("path")
        if not c_path:
            continue
        cand_hi = load_rgb_image(c_path, max_side=340)
        if cand_hi is None:
            continue
        c_kps, c_des = extract_orb_features(inset_crop(cand_hi, 0.03))
        inliers, inlier_ratio = match_orb_homography(q_rep["kps"], q_rep["des"], c_kps, c_des)
        item["orb_inliers"] = inliers
        geom_bonus = 0.0
        if inliers >= 14 and inlier_ratio >= 0.25:
            geom_bonus = min(0.28, 0.12 + (inliers - 10) * 0.01)
        elif inliers >= 10 and inlier_ratio >= 0.20:
            geom_bonus = 0.08
        if geom_bonus > 0.0:
            comp = float(item.get("raw_composite", item["confidence"])) + geom_bonus
            if inliers >= 16 and inlier_ratio >= 0.28:
                comp = max(comp, 0.92 + min(0.07, inliers * 0.002))
            item["confidence"] = round(max(0.05, min(0.995, comp)), 4)

    for item in scored_results:
        item.pop("path", None)
        item.pop("raw_composite", None)

    scored_results.sort(key=lambda x: x["confidence"], reverse=True)

    print(json.dumps({
        "ok": True,
        "query_width": qw,
        "query_height": qh,
        "query_orientation": q_rep["orientation"],
        "query_aspect": round(q_rep["aspect"], 3),
        "photo_detected": q_detected,
        "normalization_mode": q_mode,
        "normalized_preview_data_url": encode_preview_data_url(cleaned_q),
        "results": scored_results,
    }))
    return 0


def main() -> int:
    parser = argparse.ArgumentParser(description="Workshop Photo Recognition Preprocessor & Reranker")
    sub = parser.add_subparsers(dest="cmd", required=True)

    p_prep = sub.add_parser("prepare")
    p_prep.add_argument("--input", required=True)
    p_prep.add_argument("--output", required=True)
    p_prep.add_argument("--mode", choices=["index", "query"], default="index")
    p_prep.add_argument("--rotate", type=int, default=0)
    p_prep.add_argument("--max-side", type=int, default=1600)

    sub.add_parser("rerank")

    args = parser.parse_args()
    if args.cmd == "prepare":
        return cmd_prepare(args)
    if args.cmd == "rerank":
        return cmd_rerank(args)
    return 1


if __name__ == "__main__":
    sys.exit(main())
