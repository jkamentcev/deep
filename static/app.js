const byId = (id) => document.getElementById(id);
const chat = byId("chat");
const messages = byId("messages");
const form = byId("composer");
const prompt = byId("prompt");
const picker = byId("picker");
const modelPicker = byId("model");
let threads = [];
let current = null;
let uploads = [];
let generation = null;
let selection = 0;
const previewUrls = new Set();

function node(tag, className, value) {
  const element = document.createElement(tag);
  if (className) element.className = className;
  if (value) element.textContent = value;
  return element;
}

function status(value = "") {
  byId("status").textContent = value;
}

async function request(path, options = {}) {
  return requestUrl(apiUrl(path), options);
}

async function requestUrl(url, options = {}) {
  const response = await fetch(url, {
    ...options,
    headers: { "X-Deep-Request": "1", ...options.headers },
  });
  if (!response.ok) {
    const body = await response.json().catch(() => ({}));
    throw new Error(typeof body.detail === "string" ? body.detail : `HTTP ${response.status}`);
  }
  return response;
}

function apiUrl(path) {
  return `/index.php?route=${encodeURIComponent(path)}`;
}

const statsPanel = byId("stats");
const numberFormat = new Intl.NumberFormat("ru");

function tokenLine(label, value) {
  const format = (count) => numberFormat.format(Number(count));
  return node("p", "", `${label}: ${format(value.total_tokens)} всего · ${format(value.prompt_tokens)} вход · ${format(value.completion_tokens)} ответ`);
}

function forecastRows(balance, forecast) {
  const rows = [node("strong", "", "Прогноз по балансу")];
  if (balance.error || !balance.balances.length) {
    rows.push(node("p", "", "Прогноз появится, когда DeepSeek вернёт сумму баланса."));
    return rows;
  }
  const funded = balance.balances.filter((entry) => Number(entry.total_balance) > 0);
  if (!funded.length) {
    rows.push(node("p", "", "Средства закончились."));
    return rows;
  }
  if (forecast.days < 2) {
    rows.push(node("p", "", "Прогноз появится после первого дня учёта расходов."));
    return rows;
  }
  const date = new Intl.DateTimeFormat("ru", { dateStyle: "medium" });
  const amount = new Intl.NumberFormat("ru", { maximumFractionDigits: 7 });
  const when = (days) => days > 3650 ? "более 10 лет"
    : days < 1 ? `через ≈ ${Math.max(1, Math.ceil(days * 24))} ч`
    : date.format(Date.now() + days * 86400000);
  for (const entry of funded) {
    const daily = forecast.per_day[entry.currency];
    if (!daily || daily.low <= 0) continue;
    const remaining = Number(entry.total_balance);
    rows.push(
      node("p", "", `≈ ${amount.format(daily.low)}–${amount.format(daily.high)} ${entry.currency}/день`),
      node("p", "", `Хватит до: ${when(remaining / daily.high)} – ${when(remaining / daily.low)}`),
    );
  }
  if (rows.length === 1) rows.push(node("p", "", "Недостаточно данных о расходе."));
  else rows.push(node("p", "muted", `По расходу в DEEP за ${forecast.days} дн. Разброс зависит от тарифа.`));
  return rows;
}

async function refreshStats() {
  const button = byId("refresh-stats");
  if (button.disabled) return;
  button.disabled = true;
  const note = byId("stats-status");
  note.textContent = "Загружаем статистику…";
  try {
    const data = await (await request("/api/stats")).json();
    const { balance, usage } = data;
    const rows = [];
    if (balance.error) {
      byId("balance-summary").textContent = "Баланс: недоступен";
      rows.push(node("p", "", balance.error));
    } else {
      const amounts = balance.balances.map((entry) => `${entry.total_balance} ${entry.currency}`);
      byId("balance-summary").textContent = amounts.length
        ? `Баланс: ${amounts.join(" · ")}`
        : "Баланс: нет данных";
      for (const entry of balance.balances) {
        rows.push(node("p", "", `${entry.total_balance} ${entry.currency}`));
      }
      if (!balance.available) rows.push(node("p", "", "Недостаточно средств для генерации"));
      else if (!rows.length) rows.push(node("p", "", "DeepSeek не сообщил сумму баланса"));
    }
    byId("account-balance").replaceChildren(...rows);
    byId("balance-forecast").replaceChildren(...forecastRows(balance, usage.forecast));
    byId("token-usage").replaceChildren(
      node("strong", "", "Расход токенов в DEEP"),
      usage.last ? tokenLine("Последний ответ", usage.last) : node("p", "", "Ответов с учтённым расходом пока нет"),
      tokenLine(`Все учтённые запросы (${numberFormat.format(Number(usage.totals.requests))})`, usage.totals),
    );
    note.textContent = "";
  } catch (error) {
    byId("balance-summary").textContent = "Баланс: недоступен";
    note.textContent = error.message;
  } finally {
    button.disabled = false;
  }
}

statsPanel.addEventListener("toggle", () => {
  if (statsPanel.open && !byId("account-balance").childElementCount) refreshStats();
});
byId("refresh-stats").onclick = refreshStats;
document.addEventListener("pointerdown", (event) => {
  if (statsPanel.open && !statsPanel.contains(event.target)) statsPanel.open = false;
});
document.addEventListener("keydown", (event) => {
  if (event.key === "Escape" && statsPanel.open) {
    statsPanel.open = false;
    byId("balance-summary").focus();
  }
});

const promptDialog = byId("model-prompt-dialog");
const promptEditor = byId("model-prompt-text");
const promptStatus = byId("model-prompt-status");
const openPrompt = byId("edit-model-prompt");
const resetPrompt = byId("reset-model-prompt");
const savePrompt = byId("save-model-prompt");
let editingModel = null;
let promptLoaded = false;
let customPrompt = false;

function setPromptBusy(busy) {
  openPrompt.disabled = busy;
  promptEditor.disabled = busy || !promptLoaded;
  savePrompt.disabled = busy || !promptLoaded;
  resetPrompt.disabled = busy || !promptLoaded || !customPrompt;
}

openPrompt.onclick = async () => {
  editingModel = modelPicker.value;
  promptLoaded = false;
  promptEditor.value = "";
  byId("model-prompt-title").textContent = `Системный промпт · ${modelPicker.selectedOptions[0].textContent}`;
  promptStatus.textContent = "Загружаем промпт…";
  setPromptBusy(true);
  promptDialog.showModal();
  try {
    const url = `${apiUrl("/api/model-prompt")}&model=${encodeURIComponent(editingModel)}`;
    const data = await (await requestUrl(url)).json();
    promptEditor.value = data.prompt;
    customPrompt = data.custom;
    promptLoaded = true;
    promptStatus.textContent = "";
  } catch (error) {
    promptStatus.textContent = error.message;
  } finally {
    setPromptBusy(false);
    if (promptDialog.open && promptLoaded) promptEditor.focus();
  }
};

async function writePrompt(text) {
  if (!promptLoaded || savePrompt.disabled) return;
  setPromptBusy(true);
  promptStatus.textContent = "Сохраняем…";
  try {
    const response = await request("/api/model-prompt", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ model: editingModel, prompt: text }),
    });
    const data = await response.json();
    promptEditor.value = data.prompt;
    customPrompt = data.custom;
    promptStatus.textContent = data.custom ? "Промпт сохранён" : "Стандартный промпт восстановлен";
  } catch (error) {
    promptStatus.textContent = error.message;
  } finally {
    setPromptBusy(false);
  }
}

byId("model-prompt-form").onsubmit = (event) => {
  event.preventDefault();
  writePrompt(promptEditor.value);
};
resetPrompt.onclick = () => writePrompt("");
byId("close-model-prompt").onclick = () => promptDialog.close();

function drawThreads() {
  const rows = threads.map((thread) => {
    const row = node("div", `thread${current === thread.id ? " current" : ""}`);
    const select = node("button", "select", thread.title);
    select.title = thread.title;
    select.onclick = () => openThread(thread.id).catch((error) => status(error.message));
    const remove = node("button", "delete", "×");
    remove.setAttribute("aria-label", `Удалить: ${thread.title}`);
    remove.onclick = async () => {
      if (!confirm(`Удалить диалог «${thread.title}»?`)) return;
      try {
        await request(`/api/threads/${thread.id}`, { method: "DELETE" });
        await refreshThreads();
        if (current === thread.id) await openThread(threads[0]?.id ?? null);
      } catch (error) {
        status(error.message);
      }
    };
    row.append(select, remove);
    return row;
  });
  byId("threads").replaceChildren(...rows);
  byId("title").textContent = threads.find((thread) => thread.id === current)?.title ?? "Новый диалог";
}

async function refreshThreads() {
  threads = await (await request("/api/threads")).json();
  drawThreads();
}

function renderText(target, text, syntax = true) {
  const fence = "\x60\x60\x60";
  const pattern = new RegExp(fence + "([^\\n]*)\\n([\\s\\S]*?)(?:" + fence + "|$)", "g");
  target.replaceChildren();
  let offset = 0;
  for (const match of text.matchAll(pattern)) {
    if (match.index > offset) target.append(node("div", "text", text.slice(offset, match.index)));
    const block = node("div", "code");
    const bar = node("div", "code-bar");
    const copy = node("button", "", "Копировать");
    copy.type = "button";
    copy.onclick = async () => {
      try {
        await navigator.clipboard.writeText(match[2]);
        copy.textContent = "Скопировано";
      } catch {
        status("Браузер заблокировал доступ к буферу обмена");
      }
    };
    bar.append(node("span", "", match[1].trim() || "Код"), copy);
    const pre = node("pre");
    const code = node("code", "", match[2]);
    if (syntax && window.hljs && match[2].length <= 24000) {
      const language = match[1].trim().toLowerCase().split(/\s+/)[0];
      if (language && window.hljs.getLanguage(language)) {
        code.classList.add(`language-${language}`);
        window.hljs.highlightElement(code);
      } else if (!language) {
        window.hljs.highlightElement(code);
      }
    }
    pre.append(code);
    block.append(bar, pre);
    target.append(block);
    offset = match.index + match[0].length;
  }
  if (offset < text.length) target.append(node("div", "text", text.slice(offset)));
}

function addMessage(role, text, images = []) {
  const article = node("article", role);
  const body = node("div");
  article.append(node("div", "role", role === "user" ? "Ты" : "DeepSeek"), body);
  if (role === "user") {
    body.append(node("div", "text", text));
  } else {
    renderText(body, text);
  }
  for (const source of images) {
    const image = node("img", "image");
    image.alt = "Прикреплённый скриншот";
    image.src = source;
    article.append(image);
  }
  messages.append(article);
  return body;
}

function empty() {
  const panel = node("div", "empty");
  panel.append(node("h1", "", "Что разбираем?"),
    node("p", "", "Вставь код, вывод терминала или скриншот."));
  messages.append(panel);
}

async function openThread(id) {
  const version = ++selection;
  const rows = id ? await (await request(`/api/threads/${id}/messages`)).json() : [];
  if (version !== selection) return;
  current = id;
  for (const url of previewUrls) URL.revokeObjectURL(url);
  previewUrls.clear();
  messages.replaceChildren();
  if (!rows.length) empty();
  for (const message of rows) {
    addMessage(message.role, message.content, message.images.map((image) => apiUrl(`/api/images/${image}`)));
  }
  if (generation?.thread === id) generation.body = null;
  drawThreads();
  chat.scrollTop = chat.scrollHeight;
  byId("sidebar").classList.remove("open");
  byId("toggle").setAttribute("aria-expanded", "false");
}

async function createThread() {
  const thread = await (await request("/api/threads", { method: "POST" })).json();
  threads.unshift(thread);
  await openThread(thread.id);
  return thread.id;
}

byId("new").onclick = () => createThread().then(() => prompt.focus()).catch((error) => status(error.message));
byId("toggle").onclick = () => {
  const open = byId("sidebar").classList.toggle("open");
  byId("toggle").setAttribute("aria-expanded", String(open));
};

function drawFiles() {
  modelPicker.querySelector('[value="deepseek-v4-pro"]').disabled = uploads.length > 0;
  byId("files").replaceChildren(...uploads.map((file, index) => {
    const remove = node("button", "", `${file.name || "Скриншот"} ×`);
    remove.type = "button";
    remove.setAttribute("aria-label", `Убрать ${file.name || "скриншот"}`);
    remove.onclick = () => {
      uploads.splice(index, 1);
      drawFiles();
    };
    return remove;
  }));
}

function attach(files) {
  status();
  for (const file of files) {
    if (!["image/png", "image/jpeg", "image/webp"].includes(file.type) ||
        file.size > 5 * 1024 * 1024 || uploads.length >= 3) {
      status("До трёх PNG, JPEG или WebP, каждый до 5 МБ.");
      continue;
    }
    uploads.push(file);
  }
  if (uploads.length && modelPicker.value === "deepseek-v4-pro") {
    modelPicker.value = "deepseek-flash";
    status("Для скриншотов выбрана DeepSeek Flash.");
  }
  drawFiles();
}

picker.onchange = () => {
  attach(picker.files);
  picker.value = "";
};
form.addEventListener("paste", (event) => {
  const files = Array.from(event.clipboardData.files);
  if (files.length) {
    event.preventDefault();
    attach(files);
  }
});
form.addEventListener("dragover", (event) => {
  event.preventDefault();
  form.classList.add("dragging");
});
form.addEventListener("dragleave", (event) => {
  if (!form.contains(event.relatedTarget)) form.classList.remove("dragging");
});
form.addEventListener("drop", (event) => {
  event.preventDefault();
  form.classList.remove("dragging");
  attach(event.dataTransfer.files);
});
prompt.addEventListener("keydown", (event) => {
  if (event.key === "Enter" && !event.shiftKey && !event.isComposing) {
    event.preventDefault();
    if (!generation) form.requestSubmit();
  }
});

function encode(file) {
  return new Promise((resolve, reject) => {
    const reader = new FileReader();
    reader.onload = () => resolve(reader.result.split(",")[1]);
    reader.onerror = () => reject(new Error("Не удалось прочитать скриншот"));
    reader.readAsDataURL(file);
  });
}

async function readStream(response, onDelta) {
  const reader = response.body.getReader();
  const decoder = new TextDecoder();
  let buffer = "";
  let complete = false;
  try {
    while (true) {
      const { value, done } = await reader.read();
      if (done) break;
      buffer += decoder.decode(value, { stream: true });
      let end;
      while ((end = buffer.indexOf("\n\n")) !== -1) {
        const frame = buffer.slice(0, end);
        buffer = buffer.slice(end + 2);
        if (!frame.startsWith("data: ")) continue;
        const event = JSON.parse(frame.slice(6));
        if (event.error) throw new Error(event.error);
        if (event.delta) onDelta(event.delta);
        if (event.done) complete = true;
      }
    }
    if (!complete) throw new Error("Поток ответа прервался");
  } finally {
    await reader.cancel().catch(() => {});
  }
}

byId("stop").onclick = () => generation?.controller.abort();
form.onsubmit = async (event) => {
  event.preventDefault();
  const text = prompt.value.trim();
  if (generation || (!text && !uploads.length)) return;
  const files = [...uploads];
  const model = modelPicker.value;
  const job = { controller: new AbortController(), thread: current, body: null };
  generation = job;
  byId("send").disabled = true;
  byId("stop").hidden = false;
  status("Подключаемся к DeepSeek…");
  let accepted = false;
  let answer = "";
  try {
    job.thread ??= await createThread();
    const images = await Promise.all(files.map(encode));
    const response = await request(`/api/threads/${job.thread}/stream`, {
      method: "POST",
      signal: job.controller.signal,
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ text, images, model }),
    });
    accepted = true;
    if (prompt.value.trim() === text) prompt.value = "";
    uploads = uploads.filter((file) => !files.includes(file));
    drawFiles();
    if (current === job.thread) {
      messages.querySelector(".empty")?.remove();
      const urls = files.map((file) => URL.createObjectURL(file));
      for (const url of urls) previewUrls.add(url);
      addMessage("user", text, urls);
      job.body = addMessage("assistant", "");
    }
    await readStream(response, (delta) => {
      answer += delta;
      status();
      if (current === job.thread && job.body) {
        const follow = chat.scrollHeight - chat.scrollTop - chat.clientHeight < 110;
        renderText(job.body, answer, false);
        if (follow) chat.scrollTop = chat.scrollHeight;
      }
    });
    status();
  } catch (error) {
    status(error.name === "AbortError" ? "Генерация остановлена" : error.message);
  } finally {
    if (answer && current === job.thread && job.body) renderText(job.body, answer);
    try {
      await refreshThreads();
      if (accepted && current === job.thread && !job.controller.signal.aborted) {
        await openThread(job.thread);
      }
    } catch (error) {
      status(error.message);
    }
    generation = null;
    if (accepted) refreshStats();
    byId("send").disabled = false;
    byId("stop").hidden = true;
  }
};

refreshThreads().then(() => openThread(threads[0]?.id ?? null)).catch((error) => status(error.message));
refreshStats();
