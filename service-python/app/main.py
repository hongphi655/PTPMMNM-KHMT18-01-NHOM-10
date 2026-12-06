from typing import List
from fastapi import FastAPI, HTTPException
from pydantic import BaseModel, Field

from app.generator import generate_grounded_questions

MODEL_VERSION = "fit4111-rule-grounder-v1.0"

app = FastAPI(
    title="FIT4111 Reading Question Generator Service",
    version=MODEL_VERSION,
)


class ParagraphInput(BaseModel):
    paragraph_code: str = Field(..., min_length=1, max_length=30)
    body_text: str = Field(..., min_length=1)


class GenerateRequest(BaseModel):
    request_uuid: str = Field(..., min_length=1, max_length=64)
    material_title: str = Field(..., min_length=1, max_length=200)
    requested_count: int = Field(default=5, ge=1, le=30)
    paragraphs: List[ParagraphInput] = Field(..., min_length=1)


class GeneratedQuestion(BaseModel):
    paragraph_code: str
    question_text: str
    answer_text: str
    evidence_quote: str
    is_grounded: bool


class GenerateResponse(BaseModel):
    request_uuid: str
    model_version: str
    count: int
    questions: List[GeneratedQuestion]


@app.get("/health")
def health_check():
    return {"status": "ok", "model_version": MODEL_VERSION}


@app.post("/generate", response_model=GenerateResponse)
def generate_questions(payload: GenerateRequest):
    raw_paragraphs = [p.model_dump() for p in payload.paragraphs]
    generated = generate_grounded_questions(
        material_title=payload.material_title,
        paragraphs=raw_paragraphs,
        requested_count=payload.requested_count,
    )
    if not generated:
        raise HTTPException(
            status_code=422,
            detail="Không thể trích xuất căn cứ câu hỏi từ các đoạn văn đã gửi.",
        )

    items = [
        GeneratedQuestion(
            paragraph_code=row["paragraph_code"],
            question_text=row["question_text"],
            answer_text=row["answer_text"],
            evidence_quote=row["quote"],
            is_grounded=row["is_grounded"],
        )
        for row in generated
    ]

    return GenerateResponse(
        request_uuid=payload.request_uuid,
        model_version=MODEL_VERSION,
        count=len(items),
        questions=items,
    )
