import asyncio
import base64
import io
import json
import logging
import os
import secrets
import warnings
from contextlib import asynccontextmanager, contextmanager
from pathlib import Path
from uuid import uuid4

import httpx
import pymysql
from fastapi import Depends, FastAPI, HTTPException, Request
from fastapi.responses import FileResponse, StreamingResponse
from fastapi.security import HTTPBasic, HTTPBasicCredentials
from PIL import Image, UnidentifiedImageError
from pydantic import BaseModel, Field
from starlette.concurrency import run_in_threadpool

log = logging.getLogger("uvicorn.error")
root = Path(__file__).parent / "static"
basic = HTTPBasic()
image_limit = 5 * 1024 * 1024
body_limit = 22 * 1024 * 1024
formats = {"PNG": "image/png", "JPEG": "image/jpeg", "WEBP": "image/webp"}


@contextmanager
def db():
    connection = pymysql.connect(
        host=os.environ["MYSQL_HOST"],
        port=int(os.getenv("MYSQL_PORT", "3306")),
        user=os.environ["MYSQL_USER"],
        password=os.environ["MYSQL_PASSWORD"],
        database=os.environ["MYSQL_DATABASE"],
        charset="utf8mb4",
        cursorclass=pymysql.cursors.DictCursor,
        connect_timeout=5,
        read_timeout=10,
        write_timeout=15,
    )
    try:
        with connection.cursor() as cursor:
            yield cursor
        connection.commit()
    finally:
        connection.close()


def migrate():
    with db() as cursor:
        cursor.execute("""
            CREATE TABLE IF NOT EXISTS threads (
                id CHAR(32) PRIMARY KEY,
                title VARCHAR(120) NOT NULL,
                updated_at TIMESTAMP(6) DEFAULT CURRENT_TIMESTAMP(6)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        """)
        cursor.execute("""
            CREATE TABLE IF NOT EXISTS messages (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                thread_id CHAR(32) NOT NULL,
                role VARCHAR(12) NOT NULL,
                content MEDIUMTEXT NOT NULL,
                FOREIGN KEY (thread_id) REFERENCES threads(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        """)
        cursor.execute("""
            CREATE TABLE IF NOT EXISTS attachments (
                id CHAR(32) PRIMARY KEY,
                message_id BIGINT UNSIGNED NOT NULL,
                mime VARCHAR(32) NOT NULL,
                content MEDIUMBLOB NOT NULL,
                FOREIGN KEY (message_id) REFERENCES messages(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        """)


@asynccontextmanager
async def lifespan(app):
    for key in ("DEEP_USER", "DEEP_PASSWORD", "DEEPSEEK_API_KEY"):
        if not os.getenv(key):
            raise RuntimeError(f"Missing environment variable: {key}")
    await run_in_threadpool(migrate)
    async with httpx.AsyncClient(timeout=httpx.Timeout(90, connect=10)) as client:
        app.state.client = client
        app.state.active = set()
        yield


app = FastAPI(lifespan=lifespan, docs_url=None, redoc_url=None, openapi_url=None)


def authorize(credentials: HTTPBasicCredentials = Depends(basic)):
    user_ok = secrets.compare_digest(credentials.username.encode(), os.environ["DEEP_USER"].encode())
    password_ok = secrets.compare_digest(credentials.password.encode(), os.environ["DEEP_PASSWORD"].encode())
    if not (user_ok and password_ok):
        raise HTTPException(401, "Требуется вход", headers={"WWW-Authenticate": "Basic realm=\"DEEP\""})


def mutation(request: Request, _=Depends(authorize)):
    if request.headers.get("X-Deep-Request") != "1":
        raise HTTPException(403, "Недопустимый запрос")


class Prompt(BaseModel):
    text: str = Field(max_length=100_000)
    images: list[str] = Field(default_factory=list, max_length=3)


def decode_image(value):
    try:
        data = base64.b64decode(value, validate=True)
        if len(data) > image_limit:
            raise ValueError()
        with warnings.catch_warnings():
            warnings.simplefilter("error", Image.DecompressionBombWarning)
            with Image.open(io.BytesIO(data)) as image:
                mime = formats[image.format]
                if image.width * image.height > 20_000_000:
                    raise ValueError()
                image.verify()
        return mime, data
    except (ValueError, KeyError, OSError, SyntaxError, UnidentifiedImageError,
            Image.DecompressionBombWarning, Image.DecompressionBombError):
        raise HTTPException(422, "Нужен корректный PNG, JPEG или WebP до 5 МБ") from None


def require_thread(cursor, thread, lock=False):
    query = "SELECT title FROM threads WHERE id=%s"
    if lock:
        query += " FOR UPDATE"
    cursor.execute(query, (thread,))
    row = cursor.fetchone()
    if not row:
        raise HTTPException(404, "Диалог не найден")
    return row


@app.get("/health")
def health():
    with db() as cursor:
        cursor.execute("SELECT 1")
    return {"ok": True}


@app.get("/", dependencies=[Depends(authorize)])
def home():
    return FileResponse(root / "index.html", headers={"Cache-Control": "no-store"})


@app.get("/assets/{name}", dependencies=[Depends(authorize)])
def asset(name: str):
    if name not in {"app.js", "style.css"}:
        raise HTTPException(404)
    return FileResponse(root / name, headers={"Cache-Control": "no-cache"})


@app.get("/api/threads", dependencies=[Depends(authorize)])
def threads():
    with db() as cursor:
        cursor.execute("SELECT id, title FROM threads ORDER BY updated_at DESC, id")
        return cursor.fetchall()


@app.post("/api/threads", dependencies=[Depends(mutation)])
def create_thread():
    thread = {"id": uuid4().hex, "title": "Новый диалог"}
    with db() as cursor:
        cursor.execute("INSERT INTO threads (id,title) VALUES (%s,%s)", tuple(thread.values()))
    return thread


@app.delete("/api/threads/{thread}", dependencies=[Depends(mutation)], status_code=204)
def delete_thread(thread: str):
    with db() as cursor:
        cursor.execute("DELETE FROM threads WHERE id=%s", (thread,))


@app.get("/api/threads/{thread}/messages", dependencies=[Depends(authorize)])
def messages(thread: str):
    with db() as cursor:
        require_thread(cursor, thread)
        cursor.execute("SELECT id, role, content FROM messages WHERE thread_id=%s ORDER BY id", (thread,))
        rows = cursor.fetchall()
        cursor.execute("""
            SELECT a.id, a.message_id FROM attachments a
            JOIN messages m ON m.id=a.message_id WHERE m.thread_id=%s
        """, (thread,))
        images = {}
        for item in cursor.fetchall():
            images.setdefault(item["message_id"], []).append(item["id"])
        for row in rows:
            row["images"] = images.get(row["id"], [])
        return rows


@app.get("/api/images/{image}", dependencies=[Depends(authorize)])
def attachment(image: str):
    from fastapi.responses import Response

    with db() as cursor:
        cursor.execute("SELECT mime, content FROM attachments WHERE id=%s", (image,))
        row = cursor.fetchone()
    if not row:
        raise HTTPException(404)
    return Response(row["content"], media_type=row["mime"], headers={"Cache-Control": "no-store"})


def prepare_prompt(thread, text, images):
    with db() as cursor:
        row = require_thread(cursor, thread, lock=True)
        cursor.execute("""
            SELECT id, role, content FROM (
                SELECT id, role, content FROM messages WHERE thread_id=%s
                ORDER BY id DESC LIMIT 39
            ) AS recent ORDER BY id
        """, (thread,))
        history = cursor.fetchall()
        prior_images = {}
        image_budget = 20 * 1024 * 1024 - sum(len(data) for _, data in images)
        for message in reversed(history):
            if image_budget < image_limit or message["role"] != "user":
                continue
            cursor.execute("SELECT mime, content FROM attachments WHERE message_id=%s ORDER BY id", (message["id"],))
            for item in cursor.fetchall():
                if len(item["content"]) <= image_budget:
                    prior_images.setdefault(message["id"], []).append((item["mime"], item["content"]))
                    image_budget -= len(item["content"])
        cursor.execute("INSERT INTO messages (thread_id,role,content) VALUES (%s,'user',%s)", (thread, text))
        message_id = cursor.lastrowid
        for mime, data in images:
            cursor.execute("INSERT INTO attachments VALUES (%s,%s,%s,%s)", (uuid4().hex, message_id, mime, data))
        title = row["title"] if history else (" ".join(text.split())[:72] or "Скриншот")
        cursor.execute("UPDATE threads SET title=%s, updated_at=CURRENT_TIMESTAMP(6) WHERE id=%s", (title, thread))
    result = [{"role": "system", "content": (
        "Ты помощник разработчика PHP, JavaScript, CSS, WordPress и WooCommerce. "
        "Отвечай на языке пользователя. Код оформляй в Markdown. "
        "При разборе терминала объясняй, что проверить и какой вывод вернуть."
    )}]
    for item in [*history, {"id": message_id, "role": "user", "content": text}]:
        attachments = images if item["id"] == message_id else prior_images.get(item["id"], [])
        content = item["content"]
        if attachments:
            content = [{"type": "text", "text": content or "Разбери скриншот."}]
            for mime, data in attachments:
                encoded = base64.b64encode(data).decode("ascii")
                content.append({"type": "image_url", "image_url": {"url": f"data:{mime};base64,{encoded}"}})
        result.append({"role": item["role"], "content": content or "Разбери скриншот."})
    return result


def save_answer(thread, answer):
    with db() as cursor:
        cursor.execute("""
            INSERT INTO messages (thread_id, role, content)
            SELECT id, 'assistant', %s FROM threads WHERE id=%s
        """, (answer, thread))


def event(kind, value):
    return f"data: {json.dumps({kind: value}, ensure_ascii=False)}\n\n"


@app.post("/api/threads/{thread}/stream", dependencies=[Depends(mutation)])
async def stream(thread: str, request: Request):
    payload = bytearray()
    async for chunk in request.stream():
        if len(payload) + len(chunk) > body_limit:
            raise HTTPException(413, "Слишком большой запрос")
        payload.extend(chunk)
    try:
        prompt = Prompt.model_validate_json(payload)
    except ValueError:
        raise HTTPException(422, "Некорректное сообщение или слишком много вложений") from None
    text = prompt.text.strip()
    if not text and not prompt.images:
        raise HTTPException(422, "Добавьте текст или скриншот")
    active = app.state.active
    if thread in active:
        raise HTTPException(409, "В этом диалоге уже генерируется ответ")
    active.add(thread)
    try:
        images = await run_in_threadpool(lambda: [decode_image(value) for value in prompt.images])
        context = await run_in_threadpool(prepare_prompt, thread, text, images)
    except BaseException:
        active.discard(thread)
        raise

    async def generate():
        parts = []
        error = None
        try:
            async with app.state.client.stream(
                "POST", "https://api.deepseek.com/chat/completions",
                headers={"Authorization": f"Bearer {os.environ['DEEPSEEK_API_KEY']}"},
                json={"model": os.getenv("DEEPSEEK_MODEL", "deepseek-flash"),
                      "messages": context, "stream": True, "max_tokens": 8192,
                      "thinking": {"type": "disabled"}},
            ) as response:
                if response.status_code != 200:
                    error = f"DeepSeek вернул HTTP {response.status_code}"
                else:
                    completed = False
                    async for line in response.aiter_lines():
                        if not line.startswith("data:"):
                            continue
                        data = line[5:].strip()
                        if data == "[DONE]":
                            completed = True
                            break
                        choices = json.loads(data).get("choices") or []
                        if choices and (token := choices[0].get("delta", {}).get("content")):
                            parts.append(token)
                            yield event("delta", token)
                    if not completed:
                        error = "Поток DeepSeek оборвался"
        except (httpx.HTTPError, ValueError):
            error = "Ошибка соединения с DeepSeek"
        finally:
            try:
                if parts:
                    from anyio import CancelScope

                    with CancelScope(shield=True):
                        await run_in_threadpool(save_answer, thread, "".join(parts))
            except Exception:
                log.exception("Unable to persist assistant response")
                error = "Не удалось сохранить ответ"
            finally:
                active.discard(thread)
        if error:
            yield event("error", error)
        else:
            yield event("done", True)

    return StreamingResponse(generate(), media_type="text/event-stream",
                             headers={"X-Accel-Buffering": "no", "Cache-Control": "no-cache"})
