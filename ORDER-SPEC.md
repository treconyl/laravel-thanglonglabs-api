# Route quy cách đơn cho trạm in phiếu — `GET /api/workshop/order/{mã đơn}`

**Trạng thái: ĐÃ CÀI VÀ ĐANG CHẠY THẬT trên `<api-domain>` (2026-08-26).**

Tài liệu này để bên web biết trong app vừa có thêm cái gì, vì sao, và gỡ ra thế nào
nếu cần.

---

## 1. Vì sao cần

Xưởng in có một trạm nhỏ tự in **lệnh sản xuất** ra máy POS-80 ngay khi đơn web về
(`C:\Workshop\workshop-slip` trên máy the workshop). Nó đọc `workshop-upscale/app.db`, tức là
chỉ thấy đúng những gì `POST /compose` đẩy sang:

```
url · width_cm · height_cm · photo_code · face_type · group_qr_payload · copies
```

Đo trên **4.511 ảnh** trong `app.db`: `frame_type_name` / `color_name` /
`album_lining` / `album_box` / `has_stand` / `orientation` / `notes` **chưa bao giờ
được gửi** (`product_code`, `frame_group_id`, `frame_type_id` null 4.511/4.511).
Quét 3.000 đơn tìm chuỗi `lot`/`lót`: **0 kết quả**.

Nhưng thợ ở xưởng cần đúng mấy dòng đó: **có lót album không, có hộp không, chiều
dọc hay ngang, màu bìa nào, khách ghi chú gì**. Ví dụ đơn **#2600RD** trên web ghi
rõ *"Lót album: Có lót"* — xuống tới xưởng thì mất sạch, và phiếu in ra không có
cách nào biết.

**Đã chọn cách ít đụng chạm nhất**: thêm MỘT route CHỈ ĐỌC để trạm in hỏi ngược,
thay vì sửa `ComposeOrderImagesJob` (đụng vào luồng đẩy đơn đang chạy) — luồng
`/compose` giữ **nguyên xi, không sửa một dòng nào**.

---

## 2. Đã thêm gì

| File | Việc |
|---|---|
| `app/Http/Controllers/OrderSpecController.php` | **MỚI** — controller chỉ đọc |
| `routes/api.php` | **+2 dòng**: 1 dòng `use`, 1 dòng `Route::get`. Bản sao lưu: `routes/api.php.bak-slip-2026-08-26` |

Không đụng tới model, migration, `ComposeOrderImagesJob`, `WorkshopCallbackController`
hay bất cứ file nào khác.

```php
Route::get('workshop/order/{orderCode}', [OrderSpecController::class, 'show'])
    ->name('api.workshop.order-spec');
```

`bootstrap/cache/` không có route cache ⇒ sửa `routes/api.php` là ăn ngay. **Nếu sau
này ai bật cache thì phải chạy lại `php artisan route:cache`.**

---

## 3. Bảo mật

Xác thực bằng **chính `X-WORKSHOP-TOKEN`** mà `WorkshopCallbackController` đang dùng
(`config('services.workshop.callback_token')` ← `WORKSHOP_CALLBACK_TOKEN` trong `.env`).
**Không thêm bí mật mới, không thêm bảng, không thêm user.**

⚠️ **Có một điểm CỐ Ý KHÁC `WorkshopCallbackRequest`:** chỗ đó `authorize()` trả `true`
khi token chưa được cấu hình (fail-open). Route này **fail-CLOSED** — thiếu cấu hình
là trả 401. Nó đọc dữ liệu khách hàng, cấu hình thiếu phải thành đóng chứ không được
thành mở.

Đã kiểm trên bản đang chạy:

| Gọi | Kết quả |
|---|---|
| có token đúng | **200** |
| không gửi header | **401** |
| token sai | **401** |
| đơn không tồn tại | **404** |

---

## 4. Trả về cái gì

```
GET https://<api-domain>/api/workshop/order/2600RD
X-WORKSHOP-TOKEN: <token callback>
```

```json
{
  "success": true,
  "data": {
    "order_code": "2600RD",
    "customer_name": "PIONA WEDDING",
    "shop_name": "PIONA",
    "rush": false,
    "ghi_chu": null,
    "ghi_chu_giao": null,
    "items": [
      {
        "item_id": 2380,
        "qr": "2600RD-ITEM2380",
        "product_code": "AB2535-10T-LG02-DA05",
        "product_name": "AB2535-10T-LG02-DA05 - 25x35 10TỜ",
        "width_cm": 25, "height_cm": 35,
        "face_type": "Giấy PP",
        "loai_bia": "Bìa Da Dập Logo",
        "ma_bia": "LG02",
        "mau_sac": "05",
        "chieu_huong": "Dọc",
        "is_album": true,
        "lot_album": "Có lót",
        "hop_dung": "Không mua hộp",
        "chan_de": "Không chân",
        "quantity": 1, "uploaded_quantity": 10,
        "ghi_chu": "1.jpg"
      }
    ]
  }
}
```

Nguồn từng khoá — đúng các ô đang hiện trên màn hình chi tiết đơn:

| Khoá JSON | Cột `order_items` | Ô trên web |
|---|---|---|
| `ma_bia` | `frame_type_name` | Mã bìa / loại |
| `loai_bia` | `frame_group_name` | Loại bìa / viền |
| `mau_sac` | `color_name` | Màu sắc |
| `chieu_huong` | `orientation` | Chiều hướng |
| `lot_album` | `album_lining` | Lót album |
| `hop_dung` | `album_box` + `album_box_type` | Hộp đựng |
| `chan_de` | `has_stand` | Chân đế |
| `ghi_chu` | `notes` | Ghi chú |
| `is_album` | `OrderItem::isAlbum()` | Chuyên mục |

⚠️ **`lot_album` / `hop_dung` trả `null` cho item KHÔNG phải album** — cố ý, không
phải sót. Ảnh phóng vốn không có khái niệm lót/hộp; trả chữ `"Không"` là trả lời một
câu chưa ai hỏi, và phiếu in ra sẽ nói dối thợ.

**`chan_de` đi luật riêng (đổi 2026-09-13):** hễ khách tích chân là `"Có chân"` cho
**mọi** loại hàng — Bộ khung T, Ảnh bàn, Bộ khung tự chọn (kể cả BKTC thường, nơi chân
đế 0đ vì đã gồm trong giá: không thu tiền nhưng xưởng vẫn phải lắp). Không tích thì
album vẫn `"Không chân"` như cũ, loại khác `null`. Trước ngày đó `chan_de` chỉ có ở
album, nên phiếu xưởng không bao giờ báo chân của bộ khung. Phía trạm in phải in
`chan_de` hễ khác `null` — nếu `slip_server.py` chỉ in khi `is_album` thì phải sửa bên
máy xưởng.

**`qr` là khoá ghép**: `"<mã đơn>-ITEM<order_items.id>"` — đúng chuỗi
`group_qr_payload` mà `/compose` đang gửi, nên trạm in ghép được thẳng vào nhóm ảnh
nó đã dựng từ `app.db`, không phải đoán.

---

## 5. Tải thêm cho server bao nhiêu

Gần như không. Trạm in **cache 5 phút/đơn** và chỉ hỏi khi thực sự in một phiếu —
thực tế vài chục lượt/ngày, mỗi lượt 1 câu `SELECT` đơn + items. Timeout phía trạm
in là **3 giây**; web chậm hoặc chết thì trạm in **vẫn in phiếu bình thường**, chỉ
mất mấy dòng đó (in ra chữ *"chưa hỏi được web"*).

---

## 6. Gỡ ra thế nào

```bash
cd /www/wwwroot/api
cp routes/api.php.bak-slip-2026-08-26 routes/api.php
rm app/Http/Controllers/OrderSpecController.php
```

Không có migration, không có dữ liệu phát sinh, không có gì phải dọn. Trạm in sẽ tự
quay về đúng trạng thái trước đây.

---

## 7. Nghiệm thu lại bất cứ lúc nào

```bash
cd /www/wwwroot/api
T=$(grep '^WORKSHOP_CALLBACK_TOKEN=' .env | cut -d= -f2- | tr -d '\r" ')
curl -s -H "X-WORKSHOP-TOKEN: $T" https://<api-domain>/api/workshop/order/2600RD
curl -s -o /dev/null -w '%{http_code}\n' https://<api-domain>/api/workshop/order/2600RD   # phải 401
php artisan route:list | grep workshop
```

Phía máy xưởng, dòng log đầu tiên của `slip_server.py` cho biết đang bật hay tắt:

```
Quy cách từ web: https://<api-domain>/api/workshop/order/<mã đơn>
```

Địa chỉ + token bên đó đọc thẳng từ `C:\Workshop\workshop-upscale\.env`
(`LARAVEL_API_URL` / `LARAVEL_CALLBACK_TOKEN`) nên không phải cấu hình gì thêm.

`stub_web.py` trong thư mục này giả lập đúng route trên bằng số liệu thật của đơn
2600RD, dùng để thử phía trạm in mà không cần gọi ra server.
