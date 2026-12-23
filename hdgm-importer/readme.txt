=== HDGM Importer ===
Contributors: tientaisv
Tags: import, rss, cron, hdgm, catholic
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.8.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Tự động lấy bài viết từ hdgmvietnam.com theo danh mục đã chọn.

== Description ==

HDGM Importer load cây danh mục của Hội Đồng Giám Mục Việt Nam (hdgmvietnam.com),
cho phép bật từng danh mục muốn lấy và map vào category WordPress đích.

Tính năng:

* Chọn đăng thẳng (public) hoặc để nháp chờ duyệt.
* Số bài mới tối đa trong một lượt lấy, chia đều giữa các danh mục đã bật.
* Cron tự động: 15 phút, 30 phút, 1 giờ, 3 giờ, 6 giờ, 12 giờ hoặc hằng ngày.
* Chống lấy trùng bằng mã định danh cố định của bài gốc; bài đã xóa vẫn không lấy lại.
* Ảnh bìa và ảnh trong nội dung tải về thư viện media, không hotlink.
* Hashtag cấu hình được: lấy từ bài gốc, hashtag cố định, hashtag riêng theo danh mục,
  danh sách loại trừ và giới hạn số hashtag mỗi bài.
* Ghi nguồn + link bài gốc ở cuối bài (bật/tắt được).
* Nhật ký lượt chạy và danh sách bài đã nhập ngay trong trang cài đặt.
* AI hỗ trợ (Gemini, tùy chọn): tóm tắt, hashtag, SEO, alt ảnh, gợi ý
  category, nhận diện chữ ký/chuyển ngữ và báo lỗi định dạng — không viết
  lại nội dung gốc, lỗi AI không chặn lấy bài.
* Canh đều hai lề nội dung, hình đại diện chèn đầu bài, tác giả/người
  chuyển ngữ + nguồn canh phải cuối bài (đều bật/tắt được trong cài đặt).
* Lấy bài theo link nguồn: dán link bài viết hdgmvietnam.com (nhiều link một lần),
  chọn category đích, hashtag bổ sung, trạng thái bài; bài đã lấy có thể cập nhật lại.

Lưu ý: nội dung thuộc về Hội Đồng Giám Mục Việt Nam. Hãy ghi nguồn rõ ràng và
đảm bảo việc đăng lại phù hợp với quy định của bên sở hữu nội dung.

== Installation ==

1. Tải thư mục `hdgm-importer` lên `/wp-content/plugins/` hoặc cài qua file zip.
2. Kích hoạt plugin trong menu Plugins.
3. Vào menu HDGM Importer, bật danh mục muốn lấy, map category đích, lưu cài đặt.
4. Bấm "Chạy lấy bài ngay" để test, sau đó bật cron nếu muốn chạy tự động.

== Changelog ==

= 0.8.0 =
* Bài Vatican News có video đầu bài (iframe data-src ngoài thân bài,
  og:video) nay nhập kèm video YouTube nhúng trong nội dung.

= 0.7.9 =
* Ô chọn category đích dùng Select2 multiple có tìm kiếm (thư viện đóng
  gói kèm plugin) ở widget Dashboard và tab Lấy theo link.

= 0.7.8 =
* Lấy bài theo link chọn được nhiều category đích (gõ tìm, chip gỡ được)
  ở cả tab Lấy theo link và widget Dashboard; widget thêm ô hashtag bổ sung.

= 0.7.7 =
* Nhật ký chi tiết từng bước cho mỗi lượt chạy: cấu hình, từng danh mục
  nguồn trả bao nhiêu bài / đã có bao nhiêu / mới bao nhiêu, từng bài
  nhập vào đâu (ID, trạng thái, danh mục) hoặc lỗi gì; giữ lịch sử
  20 lượt. Thông báo sau khi chạy ghi rõ nhập/bỏ qua/lỗi thay vì báo
  thành công chung chung.

= 0.7.6 =
* Một bài chỉ còn một dòng nguồn, đúng nơi đã lấy: Vatican News hoặc
  Hội Đồng Giám Mục Việt Nam. Dòng "Nguồn:" sẵn trong thân bài bị gỡ,
  tên nguồn trùng với tác giả không lặp lại. Nút "Chuẩn hóa nguồn bài
  đã lấy" sửa các bài cũ đang hiện hai nguồn.

= 0.7.5 =
* Bỏ dòng mời đăng ký newsletter của Vatican News khỏi bài mới lấy;
  nút "Dọn dòng newsletter Vatican" trong tab Chạy tay & Nhật ký gỡ
  dòng này khỏi các bài đã đăng.

= 0.7.4 =
* Widget Dashboard: bắt buộc gõ tìm và chọn Category đích trước khi lấy bài,
  không còn mặc định sẵn.

= 0.7.3 =
* Widget Dashboard có ô chọn Category WordPress đích (gõ tìm, cha › con),
  mặc định theo map đã cấu hình; kết quả báo rõ bài vào danh mục nào.

= 0.7.2 =
* AI tự xoay model: lấy danh sách model key được phép dùng, model quá tải/
  giới hạn (503/429) thì thử lại rồi chuyển model khác.

= 0.7.1 =
* Widget trên Bảng tin (Dashboard): dán link bài HDGM/Vatican News và lấy
  bài ngay, chọn đăng thẳng/nháp, không cần vào trang cài đặt.

= 0.7.0 =
* Thêm nguồn Vatican News tiếng Việt: 6 chuyên mục (Đức Giáo Hoàng, Giáo Hội,
  Thế giới, Vatican, Lời Chúa hằng ngày, Kinh nguyện) hiện trong danh sách
  map danh mục như nguồn HDGM; dán link bài vaticannews.va cũng lấy được.

= 0.6.3 =
* Xóa cache cả trang chủ tĩnh (page_on_front) khi đăng bài mới.

= 0.6.2 =
* Sau khi đăng bài tự xóa cache WP Rocket (bài viết, trang chủ, chuyên mục)
  và cache Redis/object cache liên quan, để trang chủ hiện bài mới kèm
  thumbnail ngay. Bật/tắt được trong cài đặt.

= 0.6.1 =
* Đăng bài sau khi đã gắn hình đại diện xong, tránh trang chủ/cache
  chụp phải trạng thái bài chưa có thumbnail.

= 0.6.0 =
* Trang cài đặt chia 5 tab: Cài đặt chung / Danh mục & Hashtag /
  AI & Cập nhật / Lấy theo link / Chạy tay & Nhật ký.

= 0.5.3 =
* Thêm link "Cài đặt" và "Kiểm tra cập nhật" ngay trong danh sách Plugins.

= 0.5.2 =
* Nút "Kiểm tra cập nhật ngay" trong trang cài đặt; rút ngắn thời gian
  nhớ đệm kiểm tra bản mới xuống 30 phút.

= 0.5.1 =
* Lấy đoạn giới thiệu in nghiêng ở đầu bài (sapo) vào nội dung.
* Ngày xuất bản mặc định là thời điểm lấy/đăng bài trên site này,
  không còn theo ngày của trang nguồn (bật lại được trong cài đặt).

= 0.5.0 =
* Tích hợp AI Gemini theo giai đoạn: (1) tóm tắt làm excerpt, gợi ý hashtag,
  tiêu đề SEO + meta description (Yoast/RankMath), alt text hình đại diện,
  gợi ý category khi chưa map; (2) nhận diện dòng chữ ký/chuyển ngữ trong
  thân bài để canh phải, báo lỗi định dạng trong nhật ký.
* AI không viết lại nội dung gốc; mỗi tính năng bật/tắt riêng; lỗi AI hoặc
  chưa có key thì bài vẫn nhập bình thường. Có nút kiểm tra key.

= 0.4.0 =
* Canh đều hai lề trái phải cho nội dung (giữ nguyên đoạn canh phải/giữa gốc).
* Chèn hình đại diện lên đầu nội dung.
* Ghi tác giả / người chuyển ngữ (kể cả dòng "Chuyển ngữ: ..." chỉ có ở
  thông tin bài, không nằm trong nội dung) và nguồn ở cuối bài, canh phải.
* Giữ căn lề gốc của đoạn chữ ký cuối bài thay vì bị xóa cùng style.

= 0.3.0 =
* Thêm chức năng lấy bài theo link nguồn: dán một hoặc nhiều link bài viết,
  chọn category đích (theo map / tự tạo / chọn cụ thể), hashtag bổ sung,
  trạng thái nháp hoặc đăng thẳng, tùy chọn cập nhật bài đã lấy thay vì bỏ qua.

= 0.2.1 =
* Giữ video YouTube/Vimeo nhúng trong bài: chuyển iframe thành link oEmbed
  để WordPress tự nhúng lại, thay vì bị bộ lọc HTML loại bỏ lặng lẽ.
* Đổi màn hình danh mục: không còn liệt kê 84 dòng checkbox. Bấm "Thêm danh mục"
  để tạo từng dòng map: chọn danh mục HDGM muốn lấy → category WordPress đích,
  cả hai ô đều gõ để tìm, hiển thị đường dẫn cha › con để phân biệt trùng tên.

= 0.1.0 =
* Bản pilot đầu tiên.
