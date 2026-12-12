# DEEP

Личный веб-чат для задач разработки. FastAPI отправляет сообщения напрямую в DeepSeek, транслирует ответ через SSE и хранит историю в MySQL. PNG, JPEG и WebP можно вставить из буфера обмена, перетащить в поле сообщения или выбрать с диска (до трёх по 5 МБ).

Для задач на VPS вставляйте команды и вывод терминала в диалог. Блоки кода в ответах можно копировать.

## Деплой в FASTPANEL

Workflow загружает релизы в `/var/www/fastuser/data/www/deep.jk-site.ru/.deep-releases` и обновляет ссылку `current` в каталоге сайта. На VPS приложение работает под `fastuser` как пользовательская служба systemd и слушает `127.0.0.1:8087`.

Подготовьте SSH-вход с паролем для `fastuser` на порту 22. Для запуска нужны Python 3 с модулем venv, curl и пользовательский экземпляр systemd. Включите lingering для `fastuser`, чтобы служба работала после выхода из SSH и запускалась при загрузке VPS.

Создайте файл `~/.config/deep/deep.env` под `fastuser` с правами `600`. Возьмите значения из `.env.example`. Для MySQL на том же VPS используйте `MYSQL_HOST=127.0.0.1`. При использовании той же базы история сохраняется.

В GitHub создайте окружение `production` и заполните его:

| Тип | Имя | Значение |
| --- | --- | --- |
| Variable | `DEPLOY_HOST` | DNS-имя или IP VPS |
| Variable | `DEPLOY_USER` | `fastuser` |
| Variable | `DEPLOY_PATH` | `/var/www/fastuser/data/www/deep.jk-site.ru` |
| Secret | `DEPLOY_SSH_PASSWORD` | Пароль SSH-пользователя |
| Secret | `DEPLOY_KNOWN_HOSTS` | Проверенная запись ключа VPS |

В **Settings → Secrets and variables → Actions → Variables** добавьте переменную репозитория `DEPLOY_ENABLED=true`. В Actions запустите workflow **DEEP** с ветки `main`.

После успешной проверки `/health` переключите reverse proxy в FASTPANEL на `http://127.0.0.1:8087`.
