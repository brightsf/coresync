# AGENTS.md: coresync-canon

Короткий вход для агентов. Роли, гейты и процесс этапов: b2bCRM
(`/Users/formatiai/b2bCRM/AGENTS.md`, `docs/stages/exec/WORKFLOW.md`).

## Заявка на файлы

До первого изменения кода в этом репозитории планировщик кладёт заявку
`~/exchange/claims/coresync-canon/<id>.md` (кто, ветка или worktree, пути или glob, срок `until`, формат в
`/Users/formatiai/b2bCRM/docs/stages/exec/claims.sh`) и проверяет пересечения:

```bash
bash /Users/formatiai/b2bCRM/docs/stages/exec/claims.sh check coresync-canon --except <id> <пути>
```

Пересечение с живой заявкой: договорись с её планировщиком через `ListAgents`/`SendMessage`
или жди. Заявку удаляет её планировщик при мерже или отказе; просроченная считается снятой.
Исполнитель правит только пути своей заявки, приёмщик считает файл diff вне заявки находкой.
