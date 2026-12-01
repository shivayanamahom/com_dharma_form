"""Собирает описание релиза и прямые ссылки для установщика Joomla."""

import sys
from pathlib import Path

version, repo, checksum = sys.argv[1:]
root = Path(__file__).resolve().parents[1]
tag = f"v{version}"
release_notes = root / "docs" / "releases" / f"{tag}.md"
if release_notes.is_file():
    changes = release_notes.read_text(encoding="utf-8").strip()
else:
    heading = f"## {version}"
    sections = (root / "CHANGELOG.md").read_text(encoding="utf-8").splitlines()
    if heading in sections:
        lines = sections[sections.index(heading) + 1:]
        end = next((i for i, line in enumerate(lines) if line.startswith("## ")), len(lines))
        changes = "## Что нового\n\n" + "\n".join(lines[:end]).strip()
    else:
        changes = f"История изменений доступна в [CHANGELOG.md](https://github.com/{repo}/blob/{tag}/CHANGELOG.md)."

url = f"https://github.com/{repo}/releases/download/{tag}/pkg_dharma_form-{version}.zip"
latest = f"https://github.com/{repo}/releases/latest/download/pkg_dharma_form.zip"
print(f"""{changes}

## Установка или обновление через Joomla

В админке Joomla откройте **Система → Установка → Расширения → Установить по URL-адресу**. Вставьте адрес пакета и нажмите **Проверить и установить**.

```text
{url}
```

[Скачать пакет версии {version}]({url}) · [Пакет последней версии]({latest})

Для уже установленного компонента обновление также доступно в **Система → Обновление → Расширения**.

**Требования** — Joomla 5.2+ или 6, PHP 8.2+.

**SHA-256** — `{checksum}`
""")
