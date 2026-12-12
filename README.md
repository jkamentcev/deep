# DEEP

Личный веб-чат для задач разработки. FastAPI отправляет сообщения напрямую в DeepSeek, транслирует ответ через SSE и хранит историю в MySQL. PNG, JPEG и WebP можно вставить из буфера обмена, перетащить в поле сообщения или выбрать с диска (до трёх по 5 МБ).

Для задач на VPS вставляйте команды и вывод терминала в диалог. Блоки кода в ответах можно копировать.

## Деплой в FASTPANEL

GitHub Actions отправляет архив релиза через SFTP под учёткой сайта `deep` в папку `.deep-incoming`. Включите SFTP в карточке сайта FASTPANEL и проверьте, что при входе открывается каталог сайта.

В GitHub создайте окружение `production`:

| Тип | Имя | Значение |
| --- | --- | --- |
| Variable | `DEPLOY_HOST` | DNS-имя или IP VPS |
| Variable | `DEPLOY_PORT` | `2222` |
| Variable | `DEPLOY_USER` | `deep` |
| Variable | `DEPLOY_PATH` | `.`, если SFTP открывается в каталоге сайта |
| Secret | `DEPLOY_SSH_PASSWORD` | Пароль SFTP-учётки `deep` |
| Secret | `DEPLOY_KNOWN_HOSTS` | Проверенная запись ключа SFTP-сервера для порта 2222 |

В **Settings → Secrets and variables → Actions → Variables** добавьте переменную репозитория `DEPLOY_ENABLED=true`. В Actions запустите workflow **DEEP** с ветки `main`.

### Запуск архивов на VPS

Один раз подготовьте для системного пользователя `fastuser` Python 3 с модулем venv, curl и пользовательский экземпляр systemd с включённым lingering. Создайте `~/.config/deep/deep.env` с правами `600` по образцу `.env.example`. Для MySQL на том же VPS используйте `MYSQL_HOST=127.0.0.1`.

Установите проверенную копию `deploy/receive.sh` в `~/.config/deep/receive.sh`. Настройте запуск `bash "$HOME/.config/deep/receive.sh"` по расписанию от `fastuser`, например через планировщик задач FASTPANEL. Скрипт берёт законченные архивы, разворачивает релизы в `.deep-releases` и обновляет `current` в каталоге сайта. Новый экземпляр DEEP слушает `127.0.0.1:8087`.

После успешной проверки `/health` переключите reverse proxy в FASTPANEL на `http://127.0.0.1:8087`. Держите каталоги релизов и входящих архивов закрытыми для HTTP.
