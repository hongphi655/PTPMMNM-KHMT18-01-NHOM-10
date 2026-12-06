import re
from typing import List, Dict, Any


def split_sentences(text: str) -> List[str]:
    parts = re.split(r"(?<=[.!?])\s+", text.strip())
    return [p.strip() for p in parts if len(p.strip()) >= 15]


def generate_grounded_questions(
    material_title: str,
    paragraphs: List[Dict[str, Any]],
    requested_count: int = 5,
) -> List[Dict[str, Any]]:
    """
    Sinh câu hỏi ôn tập bám sát từng đoạn văn (P01, P02, ...).
    Mỗi câu hỏi gắn đúng paragraph_code và quote căn cứ trích từ đoạn văn đó.
    """
    results: List[Dict[str, Any]] = []
    if not paragraphs or requested_count <= 0:
        return results

    candidates: List[Dict[str, Any]] = []
    for p in paragraphs:
        code = str(p.get("paragraph_code", "")).strip()
        body = str(p.get("body_text", "")).strip()
        if not code or not body:
            continue

        sentences = split_sentences(body) or [body]
        for idx, sent in enumerate(sentences):
            clean_sent = sent.rstrip(".!?").strip()
            candidates.append(
                {
                    "paragraph_code": code,
                    "quote": clean_sent,
                    "question_text": (
                        f"[{code} - {material_title}] Nội dung chính được nêu "
                        f"ở ý thứ {idx + 1} là gì?"
                    ),
                    "answer_text": clean_sent,
                    "is_grounded": True,
                }
            )

    if not candidates:
        return results

    for i in range(requested_count):
        base = candidates[i % len(candidates)]
        item = dict(base)
        if i >= len(candidates):
            round_num = (i // len(candidates)) + 1
            item["question_text"] = (
                f"[{base['paragraph_code']} - {material_title}] Hãy tóm tắt "
                f"lại căn cứ cốt lõi (lần hỏi {round_num}):"
            )
        results.append(item)

    return results
