# Plugin WordPress: HDGM Importer — Spec v0.1

Chốt với Tài ngày 20/12/2026. Nguồn: https://hdgmvietnam.com (Next.js, không RSS/WP REST;
API công khai của chính site đã kiểm chứng chạy ngày 20/12/2026).

## Nguồn dữ liệu (đã kiểm chứng)

- Cây danh mục: `GET https://hdgmvietnam.com/api/categories`
  → 13 mục gốc, 84 nút; mỗi nút có `id`, `name`, `code`, `data[]` (mục con).
- Bài theo danh mục: `GET https://api.client.hdgmvietnam.com/api/v1/articles/category-codes/{code}?page=1&pageSize=N`
  → `results[]` mới nhất trước; mỗi bài có `id` (UUID), `title`, `photo`, `link` (slug),
  `metaDescription`, `publishDate`, `authorName`, `categories[]`.
- Chi tiết bài: `GET https://api.client.hdgmvietnam.com/api/v1/articles/links/{slug}`
  → thêm `content` (HTML), `photoUrl`, `tags[]` (name + noMark), `tagCodes[]`, `author`.
- Lưu ý: API không công bố chính thức cho bên thứ ba; cấu trúc có thể đổi.
  Plugin tập trung mọi đường dẫn API vào một class client duy nhất để sửa một chỗ khi họ đổi.

## Cài đặt (trang admin riêng, capability manage_options)

### Chung
- Trạng thái bài khi nhập: **Đăng thẳng (publish)** hoặc **Nháp (draft)** — user chọn.
- Số bài mỗi lần lấy: số bài MỚI tối đa nhập trong một lượt chạy (không phải tổng bài trong cate).
  Tính tổng cho cả lượt, chia vòng tròn giữa các cate đã chọn để cate nào cũng có phần.
- Cron: tắt / 15 phút / 30 phút / 1 giờ / 3 giờ / 6 giờ / 12 giờ / hằng ngày.
  Đổi cài đặt là lịch cron cập nhật ngay. Ghi chú trong UI: WP-Cron chạy khi có truy cập;
  site ít khách nên gắn cron thật từ server gọi wp-cron.php.
- Tác giả mặc định cho bài nhập; giữ ngày đăng gốc hoặc dùng ngày nhập.
- Ghi nguồn cuối bài: bật/tắt, mẫu chữ kèm link bài gốc.

### Danh mục (map cate nguồn → category WordPress)
- Load cây cate từ API (cache transient 12 giờ, nút "Làm mới danh mục").
- Mỗi cate nguồn một dòng: checkbox bật lấy + dropdown chọn category WordPress đích
  (kèm lựa chọn "Tự tạo category trùng tên" và "Không lấy").
- Một cate nguồn map vào đúng một category đích; nhiều cate nguồn có thể cùng vào một đích.
- Bài thuộc nhiều cate nguồn: nhập một lần, gắn các category đích của mọi cate đã bật mà bài thuộc về.

### Hashtag (tag WordPress)
- Lấy hashtag từ bài gốc: bật/tắt (nguồn có sẵn tags[]/tagCodes[]).
- Hashtag cố định: thêm vào mọi bài nhập (nhập cách nhau dấu phẩy, vd: HDGM, Giáo Hội Việt Nam).
- Hashtag riêng theo cate: mỗi dòng map cate có ô hashtag bổ sung cho cate đó.
- Danh sách loại trừ: hashtag nguồn không bao giờ lấy.
- Giới hạn số hashtag tối đa mỗi bài (0 = không giới hạn).
- Chuẩn hóa: giữ tên hiển thị có dấu, WordPress tự tạo slug; bỏ trùng lặp không phân biệt hoa thường;
  không tạo tag rỗng/tag quá dài.

### Ảnh
- Ảnh bìa: tải về thư viện media, đặt làm featured image.
- Ảnh trong nội dung: tải từng ảnh về media, thay link trong HTML sang link local.
- Chống tải trùng ảnh: nhớ URL gốc → attachment ID (postmeta trên attachment),
  ảnh đã tải lần trước thì dùng lại.
- Ảnh tải lỗi: giữ link gốc, ghi vào nhật ký, không làm hỏng cả bài.

## Chống lấy trùng
- Bảng riêng `wp_hdgm_imported`: `source_id` (UUID, UNIQUE), `post_id`, `source_url`,
  `category_code`, `imported_at`, `status`.
- Trước khi nhập kiểm tra bảng này; bài đã xóa khỏi WordPress vẫn không bị lấy lại.
- Trang nhật ký: xem bài đã nhập, nút "Cho phép lấy lại" từng bài (xóa dòng trong bảng).
- Postmeta trên bài nhập: `_hdgm_source_id`, `_hdgm_source_url`, `_hdgm_author_name`.

## Lượt chạy (cron hoặc nút "Chạy ngay")
1. Khóa transient chống chạy chồng; lượt sau bỏ qua nếu lượt trước chưa xong.
2. Với mỗi cate đã bật: lấy trang 1..n cho tới khi đủ bài mới chưa nhập hoặc hết bài mới.
   Dừng sớm khi gặp toàn bài đã nhập (bài mới nhất trước nên phía sau càng cũ).
3. Gom ứng viên, cắt theo số bài mỗi lần lấy, sắp cũ trước mới sau.
4. Từng bài: tải chi tiết → làm sạch HTML (wp_kses_post, bỏ style inline/data-mce,
   sửa link tương đối) → tải ảnh bìa + ảnh nội dung → tạo post với category/tag/trạng thái
   theo cài đặt → ghi bảng chống trùng.
5. Lỗi từng bài không chặn các bài khác; ghi nhật ký lượt chạy (thời gian, số bài nhập,
   số bỏ qua, lỗi) hiển thị trong trang cài đặt.
6. Gọi API lịch sự: timeout 15s, User-Agent rõ ràng, nghỉ ngắn giữa các request,
   không retry dồn dập khi API lỗi.

## Bảo mật / chuẩn plugin
- Mọi form/AJAX: capability check + nonce. Sanitize đầu vào, escape đầu ra.
- HTML nguồn coi như không tin cậy: wp_kses_post trước khi lưu.
- URL ảnh tải về chỉ chấp nhận http/https, kiểm tra mime ảnh thật khi sideload.
- Gỡ cài đặt: xóa option/bảng của plugin; không xóa bài đã nhập và ảnh đã tải (dữ liệu của site).
- Tiền tố `hdgm_` / namespace riêng; ABSPATH guard; i18n text domain `hdgm-importer`.

## Chưa chốt / cần Tài quyết khi dựng
- Tên plugin hiển thị và slug thư mục.
- Site đích: phiên bản WordPress/PHP, single hay multisite.
- Có cần nhập cả video/audio nhúng (embedId/mediaFiles trong API) ở v1 không.

## Lấy bài theo link nguồn (v0.3.0, Tài yêu cầu 22/12/2026)
- Dán 1–20 link bài viết hdgmvietnam.com/chi-tiet/... (mỗi link một dòng).
- Category đích: theo map đã cấu hình / tự tạo theo danh mục gốc của bài / chọn cụ thể (ô gõ-tìm).
- Hashtag bổ sung riêng cho lượt dán link; trạng thái theo cài đặt chung hoặc chọn nháp/đăng thẳng.
- Bài đã lấy: mặc định bỏ qua và báo rõ; tick "cập nhật bài cũ" thì làm mới nội dung bài đã nhập, không tạo trùng.
- Link không phải bài HDGM bị báo lỗi từng dòng, không chặn các link còn lại.
