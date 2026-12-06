from fastapi.testclient import TestClient
from app.main import app

client = TestClient(app)


def test_health():
    res = client.get("/health")
    assert res.status_code == 200
    assert res.json()["status"] == "ok"


def test_generate_grounded_git_paragraph():
    payload = {
        "request_uuid": "req-demo-001",
        "material_title": "Bài 1: Hệ thống quản lý phiên bản Git",
        "requested_count": 3,
        "paragraphs": [
            {"paragraph_code": "P01", "body_text": "Git là một hệ thống quản lý phiên bản phân tán mã nguồn mở."},
            {"paragraph_code": "P02", "body_text": "Git lưu lịch sử các thay đổi của mã nguồn theo từng ảnh chụp trạng thái (snapshot)."},
            {"paragraph_code": "P03", "body_text": "Nhờ đó, nhóm phát triển có thể làm việc song song trên nhiều nhánh và hợp nhất mã nguồn an toàn."},
        ],
    }
    res = client.post("/generate", json=payload)
    assert res.status_code == 200
    data = res.json()
    assert data["count"] == 3
    assert all(q["is_grounded"] is True for q in data["questions"])
    assert any(
        q["paragraph_code"] == "P02"
        and "Git lưu lịch sử các thay đổi" in q["answer_text"]
        for q in data["questions"]
    )
