<img width="1450" height="743" alt="image" src="https://github.com/user-attachments/assets/c2f20b81-cad3-4225-8805-ef1740e6e1d6" /># PTPMMNM-KHMT18-01-NHOM-10

Phát triển công cụ tạo câu hỏi ôn tập đọc hiểu có căn cứ từ bài đọc (FIT4111 - Đề 18)

## Kiến trúc hệ thống

- **PostgreSQL 17 (Windows Host)**: lưu dữ liệu database `fit4111_qg` (`users`, `courses`, `materials`, `paragraphs`, `generation_batches`, `questions`).
- **Python FastAPI Service (`service-python`, cổng `8000`)**: tách câu và sinh câu hỏi nháp có gắn mã đoạn căn cứ (`P01`, `P02`...) qua `POST /generate`.
- **PHP Web App (`app-php`, cổng `8080`)**: giao diện quản lý học liệu, sinh câu hỏi nháp, chỉnh sửa/duyệt câu hỏi và xuất ngân hàng câu hỏi ôn tập.

---

### 1. Khởi động lại dịch vụ Python FastAPI trên cổng `8000`

* **Vị trí:** Terminal 1 trong VS Code (Ubuntu).
* **Thao tác:** Mở terminal Ubuntu trong VS Code, kích hoạt môi trường ảo `.venv` và bật lại FastAPI:

```bash
cd ~/projects/fit4111-de18/service-python
source .venv/bin/activate
python -m uvicorn app.main:app --host 127.0.0.1 --port 8000 --reload
```
* **Verification:** Dòng log hiển thị `Application startup complete` và mở `http://127.0.0.1:8000/health` trả về `{"status":"ok","model_version":"fit4111-rule-grounder-v1.0"}`.

### 2. Khởi động lại web PHP trên cổng `8080`

* **Vị trí:** Terminal 2 trong VS Code (Ubuntu).
* **Thao tác:** Bấm nút `+` trên thanh Terminal của VS Code để mở thêm một tab Ubuntu mới và chạy lệnh bash khởi động web PHP:

```bash
cd ~/projects/fit4111-de18/app-php
php -S 127.0.0.1:8080 -t public
