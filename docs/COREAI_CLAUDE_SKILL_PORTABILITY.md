# CoreAI- und Claude-Skill-Kompatibilität

Stand: 0.8.42 (02.12.2026). Übernommen aus dem Entwurf von PR #133 (29.10.2026) und auf den heutigen Stand gebracht.

## Zwei getrennte Entdeckungssysteme

Die CoreAI-Runtime nutzt `skills/catalog.json`, die registrierten `skills/<id>/SKILL.md` und die Auswahl mit `[SKILL: <id>]`. Seit 0.5.82 lädt Mara zusätzlich Referenzpläne aus `skills/<id>/references/*.md` auf Anforderung mit `[SKILL: <id>/references/DATEI.md]` (höchstens 4000 Byte je Datei, je nach Kontextfenster zwei, eine oder keine pro Antwort). Skripte werden nie geladen oder ausgeführt. Der verpflichtende `werkzeuge`-Skill, die Grenze von 2400 Byte je Anleitung, der Vollindex unter 3600 Byte und die globale serielle Modellwarteschlange bleiben bestehen.

Claude Code erkennt Projekt-Skills dagegen unter `.claude/skills/<name>/SKILL.md`. Der Ordner `skills/<name>/` dieses Repositorys wird dort nicht automatisch als Projekt-Skill entdeckt; ein Merge in CoreAI registriert also keine Skills in Claude Code.

## Gemeinsames Format

Jede CoreAI-Anleitung hat YAML-Frontmatter mit `name` und `description` und danach den Markdown-Text. Dieses Grundformat ist auch für Claude lesbar, Referenzdateien unter `references/` ebenso. Ein Text in einer Referenz gibt weder in CoreAI noch in Claude zusätzliche Werkzeuge oder Rechte.

## Ein späterer Export (nur auf ausdrücklichen Wunsch)

1. Quelle bleibt `skills/<id>/`; keine zweite, unabhängig bearbeitete Kopie.
2. Ein geprüfter Export nach `.claude/skills/<id>/` oder in ein ZIP kopiert nur; vorher Lizenz, Größe, Skriptrechte und Namenskonflikte prüfen.
3. Ein Export führt keine fremden Skripte, Hooks, Plugins oder MCP-Server aus.
4. Erkennung und das Nachladen von Referenzen in einer echten Claude-Sitzung testen; korrektes Frontmatter allein beweist keine Einbindung.

## Prüfliste

- [ ] Die CoreAI-Skill-Auswahl und das Laden von Referenzplänen funktionieren unverändert (`php scripts/skills-selftest.php`).
- [ ] Jede `SKILL.md` hat gültiges Frontmatter und höchstens 2400 Byte Anleitung.
- [ ] Ein Claude-Code-Projekt erkennt eine korrekt eingebundene Kopie unter `.claude/skills/<id>/`.
- [ ] Fehlende Werkzeuge werden als fehlend genannt, nicht als erfolgreich aufgerufen.

Status: Planung. Es gibt keinen Export nach `.claude/skills/` und keine Änderung am CoreAI-Loader.
