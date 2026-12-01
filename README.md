# BẮC DU (TRAVEL PLANNER)
**Nền tảng lịch trình 12 tháng, Trợ lý AI & Kế hoạch du lịch miền Bắc (Cinematic Web Application)**

> Bài tập lớn môn: **Phát triển ứng dụng trên nền Web**  
> Repository: [https://github.com/trankhanhtoan286/Bac_Du_Travel_Planner](https://github.com/trankhanhtoan286/Bac_Du_Travel_Planner)  
> Live Demo: [https://bacdu.onrender.com/](https://bacdu.onrender.com/)

---

## 1. Giới thiệu tổng quan
**Bắc Du** là ứng dụng web quản lý lịch trình du lịch thông minh, giúp người dùng giải quyết trọn vẹn 6 bài toán khi lên kế hoạch khám phá miền Bắc:
1. **Khám phá thời điểm lý tưởng 12 tháng:** Bánh xe tương tác 12 tháng theo mùa vụ (tự động nhận tháng hiện tại theo giờ Việt Nam `Asia/Ho_Chi_Minh`: mùa hoa mận, mùa lúa chín, săn mây cao nguyên, lễ hội đầu xuân, vịnh biển mùa hè).
2. **Lịch trình mẫu chi tiết (12 Itinerary Templates phủ đủ 12 tháng):** Tham khảo lộ trình theo từng chặng ngày được biên soạn chuẩn xác kèm sổ cái dự toán kinh phí không tính trùng.
3. **Mạng lưới 73 tọa độ thực địa 3 nhóm:** Danh bạ địa điểm chuẩn hóa phân theo 3 nhóm (Tham quan, Ăn uống, Lưu trú) tích hợp bản đồ Leaflet OpenStreetMap, bộ icon bản sắc vùng miền (`vnlogos`) và điều hướng Google Maps.
4. **Cá nhân hóa & Điều hành chuyến đi (Trip Coordinator):** Sao chép mẫu thành chuyến đi cá nhân chỉ với 1 cú click, đối soát ngân sách thực tế vs dự kiến, checklist hành lý, và chia sẻ liên kết chỉ đọc an toàn bằng Token bảo mật.
5. **Trợ lý AI Bắc Du đa lượt & Tối ưu tuyến GPS:** Hỏi đáp mùa đẹp/món ngon, lập lịch trình tự động theo ràng buộc ngân sách – thời gian – số người – phong cách, gom cụm điểm gần nhau theo khoảng cách Haversine (`<= 35 km`), chỉnh sửa linh hoạt nhiều lượt bằng thẻ gợi ý ngữ cảnh, yêu cầu đăng nhập bảo mật (`HTTP 401`) và lưu 1 chạm vào *Chuyến đi của tôi*.
6. **Song ngữ toàn diện Việt – Anh (`VN | EN`):** Chuyển đổi mượt mà giữa Tiếng Việt (`vi`) và Tiếng Anh Mỹ (`en-US`) trên toàn bộ 15 trang giao diện, dữ liệu 73 địa điểm, 12 lịch trình mẫu, 18 bài trải nghiệm cộng đồng và phản hồi JSON của Trợ lý AI.

---

## 2. Bảng phân công thành viên & 5 Phân hệ phát triển

| STT | Thành viên | Vai trò | Phân hệ đảm nhiệm chính | Các tệp mã nguồn phụ trách |
| :---: | :--- | :--- | :--- | :--- |
| **1** | **Trần Khánh Toàn** | **Tech Lead & AI Backend Dev** | **Kiến trúc hệ thống, Chuyến đi cá nhân & Lõi Trợ lý AI**<br>- Thiết lập kiến trúc Modular PHP thuần, PDO Prepared Statements, HTTP Security Headers & `.htaccess` bảo vệ thư mục nhạy cảm.<br>- Module Chuyến đi cá nhân, bàn điều phối lộ trình chi tiết, đối soát ngân sách chống cộng trùng và checklist.<br>- Xây dựng lõi Trợ lý AI đa lượt (phân luồng Q&A / lập lịch / chỉnh sửa), thuật toán gom cụm GPS Haversine, cổng khóa đăng nhập `401` và lưu chuyến đi 1 chạm.<br>- Đóng gói Dockerfile, cấu hình dynamic port và triển khai cloud Render.com. | `trips.php`<br>`trip_detail.php`<br>`dashboard.php`<br>`config/db.php`<br>`includes/helpers.php`<br>`includes/ai_planner.php`<br>`api/ai_chat.php`<br>`api/ai_save_trip.php`<br>`Dockerfile` |
| **2** | **Nguyễn Thị Vân** | **Database, Location & i18n Dev** | **Cơ sở dữ liệu, 73 Địa điểm thực địa & Hệ thống Đa ngôn ngữ (`VN \| EN`)**<br>- Thiết kế lược đồ CSDL quan hệ 21 bảng chuẩn hóa 3NF và chuẩn hóa 73 tọa độ thực địa miền Bắc phân theo 3 nhóm.<br>- Module hồ sơ chi tiết tọa độ tích hợp bản đồ Leaflet GPS và chỉ đường Google Maps.<br>- Xây dựng lõi song ngữ Tiếng Việt (`vi`) / Tiếng Anh Mỹ (`en-US`), xử lý chuyển đổi ngữ cảnh an toàn và bộ từ điển dịch trọn vẹn 15 trang giao diện cùng toàn bộ nội dung CSDL (12 lịch trình mẫu, 73 địa điểm, 18 bài trải nghiệm). | `locations.php`<br>`location_detail.php`<br>`database/travel_planner.sql`<br>`includes/i18n.php`<br>`includes/lang_en_us.php`<br>`includes/lang_en_us_content.php`<br>`includes/lang_en_us_db_*.php` |
| **3** | **Lò Thị Trâm** | **Frontend & UI/UX Dev** | **Giao diện Cinematic UI, Lịch trình 12 tháng & Widget Trợ lý AI**<br>- Xây dựng ngôn ngữ thiết kế điện ảnh (Cinematic UI), hệ màu Split-Tone, Typography `lining-nums` và bộ line-icon 8 tỉnh miền Bắc (`vnlogos`).<br>- Bánh xe 12 tháng trang chủ (tự nhận tháng hiện tại theo giờ Việt Nam), danh mục lịch trình mẫu và sổ cái dự toán.<br>- Xây dựng giao diện nổi Trợ lý AI Bắc Du: bộ lọc 5 ràng buộc thu gọn/mở rộng, thẻ gợi ý mở đầu động theo mùa, thẻ chỉnh sửa ngữ cảnh, lưu lịch sử hội thoại theo phiên và chống DOM XSS. | `index.php`<br>`templates.php`<br>`template_detail.php`<br>`assets/css/cinematic-landing.css`<br>`assets/css/cinematic-subpages.css`<br>`assets/css/ai-chatbot.css`<br>`assets/js/ai-chatbot.js`<br>`assets/icons/vnlogos/`<br>`assets/kit/` |
| **4** | **Lê Thị Ngọc Ánh** | **Security & Admin Dev** | **Bảo mật, Xác thực & Bàn quản trị Admin**<br>- Module đăng nhập, đăng ký, mã hóa mật khẩu Bcrypt, xác thực token CSRF (kể cả đăng xuất), giới hạn brute-force và khôi phục mật khẩu xác minh SĐT.<br>- Quản lý hồ sơ cá nhân và phân quyền 3 cấp độ (`Guest` / `User` / `Admin`).<br>- Bàn điều phối Quản trị Admin kiểm duyệt bài viết cộng đồng (Duyệt / Từ chối có lý do / Ẩn bài) và bảo vệ chống XSS quản trị. | `auth.php`<br>`admin.php`<br>`profile.php`<br>`includes/header.php`<br>`includes/footer.php` |
| **5** | **Ngô Xuân Kiên** | **Community Dev** | **Tương tác Cộng đồng, Sổ tay Yêu thích & Chia sẻ**<br>- Form viết bài trải nghiệm thực địa, chấm điểm sao, cập nhật chi phí và kiểm duyệt URL ảnh chia sẻ an toàn.<br>- Bảng tin Nhật ký cộng đồng kèm bộ lọc đa tiêu chí.<br>- Sổ tay lưu tọa độ yêu thích (AJAX không tải lại trang) và chèn nhanh vào lịch trình chuyến đi.<br>- Cơ chế sinh mã token bảo mật chia sẻ hành trình chỉ đọc và chống open-redirect. | `experiences.php`<br>`experience_form.php`<br>`favorites.php`<br>`share.php` |

---

## 3. Cấu trúc thư mục mã nguồn

```text
Travel_Planner/
├── api/
│   ├── ai_chat.php                # API Trợ lý AI Bắc Du đa lượt (yêu cầu đăng nhập 401, Q&A / lập lịch / chỉnh sửa)
│   └── ai_save_trip.php           # API lưu kế hoạch từ Trợ lý AI thành chuyến đi cá nhân 1 chạm
├── config/
│   └── db.php                     # Kết nối CSDL PDO (MySQL/SQLite), auto-init, múi giờ VN & HTTP security headers
├── database/
│   └── travel_planner.sql         # Lược đồ 21 bảng quan hệ chuẩn 3NF, 12 lịch trình mẫu & 73 tọa độ thực địa
├── includes/
│   ├── helpers.php                # Hàm tiện ích hệ thống: CSRF, sao chép lịch trình, đối soát ngân sách
│   ├── ai_planner.php             # Bộ phân tích ý định, tối ưu GPS Haversine, ràng buộc ngân sách & kết nối LLM
│   ├── i18n.php                   # Động cơ song ngữ VN/EN (output buffer an toàn HTML + chuẩn hóa số/ngày/tháng)
│   ├── lang_en_us.php             # Từ điển giao diện UI, tiêu đề trang & 68 tên địa điểm tiếng Anh
│   ├── lang_en_us_content.php     # Bản dịch lý do mùa vụ 12 tháng, tóm tắt mẫu & mô tả ngắn địa điểm
│   ├── lang_en_us_db_*.php        # 6 tệp từ điển chi tiết toàn bộ nội dung CSDL (địa điểm, lịch trình, cộng đồng)
│   ├── header.php                 # Thanh điều hướng Cinematic Navbar, nút chuyển ngôn ngữ VN | EN & phân quyền
│   └── footer.php                 # Chân trang & truyền ngữ cảnh BACDU_AI_CONFIG cho Trợ lý AI
├── assets/
│   ├── css/
│   │   ├── style.css              # Cấu hình biến màu theme & typography chung
│   │   ├── cinematic-landing.css  # Giao diện trang chủ điện ảnh, bánh xe 12 tháng
│   │   ├── cinematic-subpages.css # Giao diện các trang con, thẻ lộ trình, sổ cái
│   │   └── ai-chatbot.css         # Giao diện widget nổi Trợ lý AI, thẻ lịch trình & chip gợi ý
│   ├── js/
│   │   ├── app.js                 # Xử lý bản đồ Leaflet OpenStreetMap & tương tác chung
│   │   ├── cinematic-app.js       # Hiệu ứng điều phối góc nhìn điện ảnh & phím tắt nhanh
│   │   └── ai-chatbot.js          # Logic hội thoại đa lượt, bộ lọc 5 ràng buộc, thẻ gợi ý động & lưu phiên
│   ├── icons/vnlogos/             # Bộ line-icon SVG 8 cụm tỉnh thành & con dấu ẩm thực miền Bắc (MIT)
│   └── kit/                       # Bộ công cụ xử lý đồ họa, font chữ & camera visual
├── index.php                      # Trang chủ: Bánh xe 12 tháng (mặc định tháng hiện tại) & Cuộn phim lộ trình
├── auth.php                       # Đăng nhập, đăng ký, khôi phục mật khẩu xác minh SĐT, Bcrypt & CSRF Token
├── profile.php                    # Quản lý hồ sơ cá nhân & đổi mật khẩu
├── dashboard.php                  # Bảng tổng quan cá nhân: chuyến đi, bài viết, địa điểm đã lưu
├── templates.php                  # Khám phá danh mục 12 lịch trình mẫu theo mùa vụ 12 tháng
├── template_detail.php            # Chi tiết lịch trình mẫu, phân chặng ngày & nút "Dùng lịch trình này"
├── locations.php                  # Danh bạ 73 tọa độ thực địa theo 3 nhóm & bộ lọc 8 tỉnh thành
├── location_detail.php            # Hồ sơ tọa độ, bản đồ Leaflet GPS, giờ mở cửa & chỉ đường Google Maps
├── favorites.php                  # Sổ tay tọa độ yêu thích & chèn trực tiếp vào chuyến đi
├── trips.php                      # Quản lý danh sách chuyến đi cá nhân & tạo chuyến đi mới
├── trip_detail.php                # Bàn điều phối hành trình: Timeline chặng ngày, checklist, đối soát ngân sách
├── share.php                      # Chia sẻ chuyến đi công khai qua mã token chỉ đọc an toàn
├── experiences.php                # Bảng tin Nhật ký cộng đồng hiển thị bài viết đã duyệt
├── experience_form.php            # Form đăng bài trải nghiệm thực địa, chấm điểm sao & chi phí
├── admin.php                      # Bàn điều phối Quản trị Admin: Hàng đợi duyệt bài, quản trị users & thống kê
├── Dockerfile                     # Đóng gói container Docker (PHP 8.2 Apache + dynamic port)
└── README.md                      # Tổng quan dự án, phân công 5 thành viên & cấu trúc mã nguồn
```

---

## 4. Hướng dẫn cài đặt & Chạy ứng dụng

### 1. Chạy trực tiếp qua XAMPP
1. Copy toàn bộ thư mục `Travel_Planner` vào thư mục `htdocs` của XAMPP (`C:\xampp\htdocs\Travel_Planner`).
2. Khởi động **Apache** và **MySQL** trong XAMPP Control Panel.
3. Mở trình duyệt web và truy cập: `http://localhost/Travel_Planner/`.
   - *Hệ thống tự động kích hoạt kết nối PDO. Nếu CSDL chưa có, `config/db.php` sẽ tự khởi tạo database `travel_planner` và import dữ liệu mẫu tự động.*
   - *Hoặc bạn có thể import thủ công tệp `database/travel_planner.sql` qua giao diện phpMyAdmin.*
4. *(Tùy chọn cho Trợ lý AI)* Đặt biến môi trường `AI_API_KEY` (hoặc tạo tệp cục bộ không đẩy lên Git `config/secrets.local.php`). Nếu không cấu hình khóa API, hệ thống vẫn vận hành bình thường bằng bộ lập lịch thông minh nội bộ.

### 2. Chạy qua Docker Container
```bash
docker build -t bacdu-travel-planner .
docker run -p 8080:80 bacdu-travel-planner
```
Sau đó truy cập: `http://localhost:8080`.

---

## 5. Danh sách tài khoản Demo thử nghiệm

| Cấp quyền | Tên đăng nhập / Email | Mật khẩu | Chức năng kiểm thử |
| :--- | :--- | :---: | :--- |
| **Ban biên tập (Admin)** | `admin` (`admin@bacdu.vn`) | `123456` | Toàn quyền kiểm duyệt bài viết cộng đồng (Duyệt/Từ chối), quản lý tài khoản, xem thống kê hệ thống. |
| **Thành viên 1** | `kien` (`kien@gmail.com`) | `123456` | Tài khoản có sẵn bài viết trải nghiệm, sổ tay địa điểm yêu thích Mộc Châu. |
| **Thành viên 2** | `van` (`van@gmail.com`) | `123456` | Tài khoản có sẵn bài viết thực địa Hạ Long, danh sách địa điểm đã lưu. |
| **Thành viên 3** | `tram` (`tram@gmail.com`) | `123456` | Tài khoản phụ trách trải nghiệm Sa Pa - Y Tý. |
| **Thành viên 4** | `anh` (`anh@gmail.com`) | `123456` | Tài khoản trải nghiệm Hà Giang, kiểm tra luồng đổi mật khẩu. |
| **Thành viên 5** | `toan` (`toan@gmail.com`) | `123456` | Tài khoản có sẵn chuyến đi Ninh Bình chi tiết, đối soát ngân sách thực tế. |
