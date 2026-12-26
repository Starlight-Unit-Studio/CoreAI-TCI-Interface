# -*- coding: utf-8 -*-
"""Optional, operator-approved read-only MCP search discovery.

Only public URL results are returned. MCP snippets are never cited directly:
CoreAI's existing guarded HTTP/PDF/Browser readers must verify the document.
User-account or enterprise credentials are deliberately NOT inferred here.
"""
import json
import re


PROTOCOL = "2025-06-18"
# 0.9.32: a read-only tool name. One of its parts (split at "_" or "-") is a reading word and none is a
# writing word, up to 80 characters, ending with a letter or digit. Until 0.9.32 the name had to start
# with search_, find_, list_, get_ or read_, so free public servers (web_search_exa,
# microsoft_docs_search, aws___search_documentation) could not be used. The same pattern stands in
# api/console_composer_intent.php (COREUI_MCP_READ_TOOL).
READ_TOOL_PATTERN = (
    r"^(?=(?:.*[_-])?(?:search|find|list|get|read|fetch|query|lookup|retrieve)(?:[_-]|$))"
    r"(?!(?:.*[_-])?(?:add|apply|approve|buy|cancel|clear|commit|create|delete|deploy|destroy|disable|drop|edit"
    r"|enable|exec|execute|grant|insert|install|invite|kill|merge|modify|move|pay|publish|purge|push|put|reject"
    r"|remove|rename|replace|reset|restart|revoke|run|save|schedule|send|set|share|start|stop|submit|subscribe"
    r"|sync|transfer|trigger|uninstall|unsubscribe|update|upload|upsert|write)(?:[_-]|$))"
    r"[a-z](?:[a-z0-9_-]{0,78}[a-z0-9])?$")
READ_NAMES = re.compile(READ_TOOL_PATTERN, re.I)
# The fields of a tool's input schema that take the search words, besides the operator's field: a text, or a
# list of texts. Any other required field cannot be filled from a search, so the tool is not called.
QUERY_TEXT_FIELDS = ("query", "q", "text", "search_query", "search_phrase", "objective", "question")
QUERY_LIST_FIELDS = ("search_queries", "queries")
URL_KEYS = ("url", "uri", "link", "contentUrl")
SNIPPET_KEYS = ("snippet", "summary", "highlights", "context", "content", "text", "description")
LIST_KEYS = ("results", "items", "result", "data", "documents", "hits", "content")


def _body(response):
    # JSON-RPC is UTF-8. A text/event-stream reply without a charset would otherwise be read as Latin-1.
    content = getattr(response, "content", None)
    if isinstance(content, (bytes, bytearray)):
        return bytes(content[:200_000]).decode("utf-8", "replace")
    return str(response.text)[:200_000]


def _json_result(response):
    raw = _body(response)
    if raw.lstrip().startswith("{"):
        return json.loads(raw)
    # MCP Streamable HTTP may reply with SSE content rather than JSON.
    for line in reversed(raw.splitlines()):
        if line.startswith("data:"):
            try:
                value = json.loads(line[5:].strip())
                if isinstance(value, dict) and ("result" in value or "error" in value):
                    return value
            except (ValueError, TypeError):
                continue
    raise ValueError("mcp_response_unreadable")


def _call(endpoint, message, session="", post=None):
    if post is None:
        import requests  # optional public MCP provider only
        post = requests.post
    headers = {"Content-Type": "application/json",
               "Accept": "application/json, text/event-stream",
               "MCP-Protocol-Version": PROTOCOL}
    if session:
        headers["Mcp-Session-Id"] = session
    result = post(endpoint, json=message, headers=headers, timeout=(4, 16),
                  allow_redirects=False)
    if result.status_code >= 300:
        raise ValueError("mcp_server_unavailable")
    return _json_result(result), result.headers.get("Mcp-Session-Id", session)


def _listed_tool(endpoint, session, name, post=None):
    """The server's own description of the tool (tools/list, up to five pages), or None when it does not list it."""
    cursor = ""
    for page in range(5):
        params = {"cursor": cursor} if cursor else {}
        data, _ = _call(endpoint, {"jsonrpc": "2.0", "id": 10 + page, "method": "tools/list", "params": params},
                        session, post=post)
        if data.get("error"):
            raise ValueError("mcp_tools_list_refused")
        result = data.get("result") or {}
        for entry in result.get("tools") or []:
            if isinstance(entry, dict) and entry.get("name") == name:
                return entry
        cursor = result.get("nextCursor")
        if not isinstance(cursor, str) or not cursor:
            return None
    return None


def _schema_kind(props, name):
    spec = props.get(name)
    kind = spec.get("type") if isinstance(spec, dict) else None
    return kind if isinstance(kind, str) else ("string" if isinstance(kind, list) and "string" in kind else None)


def _arguments(schema, field, query):
    """The arguments for one search (pure): the search words in the operator's field, or in the schema's
    query field, and in every required query field; None when a required field cannot be filled."""
    text = str(query)[:200]
    schema = schema if isinstance(schema, dict) else {}
    props = schema.get("properties") if isinstance(schema.get("properties"), dict) else {}
    required = schema.get("required") if isinstance(schema.get("required"), list) else []
    takes_text = lambda name: _schema_kind(props, name) in (None, "string")
    args = {}
    if not props or field in props:
        if props and not takes_text(field):
            return None
        args[field] = text
    else:
        named = next((name for name in QUERY_TEXT_FIELDS if name in props and takes_text(name)), None)
        if named is None:
            return None
        args[named] = text
    for name in required:
        if not isinstance(name, str) or name in args:
            continue
        if name in QUERY_TEXT_FIELDS and takes_text(name):
            args[name] = text
        elif name in QUERY_LIST_FIELDS and _schema_kind(props, name) == "array":
            args[name] = [text]
        else:
            return None
    return args


def _entries(value, depth=0):
    """Result entries in the JSON a server returns: a list, or a list under a usual key, nested up to three deep."""
    if depth > 3:
        return []
    if isinstance(value, list):
        return [entry for entry in value if isinstance(entry, dict)]
    if not isinstance(value, dict):
        return []
    for key in LIST_KEYS:
        found = _entries(value.get(key), depth + 1) if isinstance(value.get(key), (list, dict)) else []
        if found:
            return found
    return [value] if any(isinstance(value.get(key), str) for key in URL_KEYS) else []


def _text_entries(text):
    """Result entries in plain text: "Title: ... URL: https://..." blocks, or <url>/<title> tags."""
    found = []
    for block in re.split(r"(?m)^(?=Title:)", text):
        match = re.search(r"(?mi)^(?:url|link|source):[ \t]*(https://\S+)", block)
        if not match:
            continue
        title = re.search(r"(?m)^Title:[ \t]*(.+)$", block)
        found.append({"url": match.group(1).rstrip(").,;>"), "title": title.group(1).strip() if title else "",
                      "snippet": block[match.end():].strip()})
    for match in re.finditer(r"<url>\s*(https://[^<\s]+)\s*</url>(?:\s*<title>([^<]*)</title>)?", text):
        found.append({"url": match.group(1), "title": (match.group(2) or "").strip()})
    return found


def _first_text(entry, keys):
    for key in keys:
        value = entry.get(key)
        if isinstance(value, list):
            value = " ".join(str(part) for part in value if isinstance(part, str))
        if isinstance(value, str) and value.strip():
            return value.strip()
    return ""


def search_public_mcp(cfg, query, guard, post=None):
    """Return URL candidates from a configured public read-only MCP tool."""
    endpoint = str(cfg.get("STU_DEEP_RESEARCH_MCP_URL") or "").strip()
    tool = str(cfg.get("STU_DEEP_RESEARCH_MCP_READ_TOOL") or "").strip()
    if not endpoint or not tool:
        return []
    if not endpoint.startswith("https://") or not READ_NAMES.fullmatch(tool):
        return []
    if guard(endpoint, cfg):
        return []
    # No auth headers, browser cookies, personal files, secret keys or
    # unrestricted tool names are accepted by this public adapter.
    init = {"jsonrpc": "2.0", "id": 1, "method": "initialize",
            "params": {"protocolVersion": PROTOCOL, "capabilities": {},
                       "clientInfo": {"name": "CoreAI Research", "version": "0.7.42"}}}
    data, session = _call(endpoint, init, post=post)
    if data.get("error"):
        return []
    # Required MCP initialized notification; a 202/204 empty response is
    # normal, so do not try to decode it as a tool result.
    notify = {"jsonrpc": "2.0", "method": "notifications/initialized"}
    sender = post
    if sender is None:
        import requests
        sender = requests.post
    headers = {"Content-Type": "application/json", "Accept": "application/json, text/event-stream",
               "MCP-Protocol-Version": PROTOCOL}
    if session:
        headers["Mcp-Session-Id"] = session
    ack = sender(endpoint, json=notify, headers=headers, timeout=(4, 12), allow_redirects=False)
    if ack.status_code >= 300:
        return []
    method = str(cfg.get("STU_DEEP_RESEARCH_MCP_QUERY_FIELD") or "query")
    if method not in ("query", "q", "text", "search_query"):
        return []
    # 0.9.32: the tool is called only as the server describes it: it must be listed, must not be marked as
    # writing, and every required field must take the search words. The worker logs the reason otherwise.
    listed = _listed_tool(endpoint, session, tool, post=post)
    if listed is None:
        raise ValueError("mcp_tool_not_listed")
    notes = listed.get("annotations") if isinstance(listed.get("annotations"), dict) else {}
    if notes.get("readOnlyHint") is False or notes.get("destructiveHint") is True:
        raise ValueError("mcp_tool_not_read_only")
    arguments = _arguments(listed.get("inputSchema"), method, query)
    if arguments is None:
        raise ValueError("mcp_tool_needs_other_arguments")
    request = {"jsonrpc": "2.0", "id": 2, "method": "tools/call",
               "params": {"name": tool, "arguments": arguments}}
    data, _ = _call(endpoint, request, session, post=post)
    if data.get("error"):
        return []
    result = data.get("result") or {}
    if result.get("isError") is True:
        raise ValueError("mcp_tool_reported_error")
    items = _entries(result.get("structuredContent"))
    for part in result.get("content") or []:
        if not isinstance(part, dict) or part.get("type") != "text":
            continue
        text = str(part.get("text") or "")
        try:
            items.extend(_entries(json.loads(text)))
        except ValueError:
            items.extend(_text_entries(text))
    output, known = [], set()
    for entry in items[:50]:
        if not isinstance(entry, dict):
            continue
        url = _first_text(entry, URL_KEYS)
        if not url.startswith("https://") or guard(url, cfg) or url in known:
            continue
        known.add(url)
        output.append({"url": url,
                       "title": _first_text(entry, ("title", "name"))[:280],
                       "content": _first_text(entry, SNIPPET_KEYS)[:700]})
        if len(output) >= 10:
            break
    return output
