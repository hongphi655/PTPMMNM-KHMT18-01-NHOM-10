# PTPMMNM-KHMT18-01-NHOM-10
Phát triển công cụ tạo câu hỏi ôn tập đọc hiểu có căn cứ từ bài đọc (FIT4111 - Đề 18)

## Kiến trúc hệ thống
- **PostgreSQL 17 (Windows Host)**: lưu dữ liệu database `fit4111_qg` (`users`, `courses`, `materials`, `paragraphs`, `generation_batches`, `questions`).
- **Python FastAPI Service (`service-python`, cổng `8000`)**: tách câu và sinh câu hỏi nháp có gắn mã đoạn căn cứ (`P01`, `P02`...) qua `POST /generate`.
- **PHP Web App (`app-php`, cổng `8080`)**: giao diện quản lý học liệu, sinh câu hỏi nháp, chỉnh sửa/duyệt câu hỏi và xuất ngân hàng câu hỏi ôn tập.

---

## Hướng dẫn khởi động lại toàn bộ hệ thống sau khi tắt máy

### 1. Kiểm tra PostgreSQL 17 trên Windows
1. Nhấn `Win + R`, gõ `services.msc` và nhấn **Enter**.
2. Tìm dịch vụ **`postgresql-x64-17`**, đảm bảo cột **Status** là **`Running`** (nếu chưa chạy, chuột phải chọn **Start** hoặc **Restart**).

### 2. Mở dự án trong WSL Ubuntu & kiểm tra IP kết nối
1. Mở terminal **Ubuntu (WSL 2)** và di chuyển vào thư mục dự án:
   ```bash
   cd ~/projects/fit4111-de18
   code .
