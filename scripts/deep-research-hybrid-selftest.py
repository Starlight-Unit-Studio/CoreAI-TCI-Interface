#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""Offline hybrid research regression. No DB, cloud account, server or browser.

Run: python3 scripts/deep-research-hybrid-selftest.py
"""
import copy
import json
import re
import sys
import threading
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
sys.dont_write_bytecode = True
sys.path.insert(0, str(ROOT / "tools"))
import coreai_deep_research as dr
import coreai_research_hybrid as hybrid
import coreai_research_quality as quality
import coreai_research_documents as documents


def check(value, reason):
    if not value:
        raise AssertionError("Hybrid Deep Research FAIL: " + str(reason))


class IO:
    def __init__(self):
        self.saved = None
        self.events = []
        self.progresses = []
        self.sources = []
        self.evidence = {}
        self.finished = None
        self.search_threads = set()
        self.fetch_threads = set()
        self.model_calls = 0

    def load_checkpoint(self):
        return copy.deepcopy(self.saved)

    def checkpoint(self, state):
        self.saved = copy.deepcopy(state)

    def cancelled(self):
        return False

    def event(self, kind, message, domains):
        self.events.append((kind, str(message), domains))

    def progress(self, states, phase, percent, searches):
        self.progresses.append((states[:], phase, percent, searches))

    def source(self, entry):
        if not any(s["n"] == entry["n"] for s in self.sources):
            self.sources.append(entry.copy())

    def store_evidence(self, number, excerpt, checksum):
        self.evidence[number] = (excerpt, checksum)

    def search(self, query):
        self.search_threads.add(threading.current_thread().name)
        if "werke" in quality.fold(query) or "romane" in quality.fold(query):
            return [{"url": "https://books.example/author",
                     "title": "Mira Solberg Romane",
                     "content": "Mira Solberg ist Autorin der Romanreihe."}]
        return [{"url": "https://studio.example/about",
                 "title": "Mira Solberg Studio",
                 "content": "Mira Solberg entwickelt Software."}]

    def fetch(self, url):
        self.fetch_threads.add(threading.current_thread().name)
        if "books.example" in url:
            return "Mira Solberg Romane", (
                "Mira Solberg hat mehrere Romane veröffentlicht. "
                "Mira Solberg arbeitet an fantastischen Geschichten. " * 8)
        return "Mira Solberg Studio", (
            "Mira Solberg entwickelt Software für kreative Projekte. "
            "Mira Solberg arbeitet an einer lokalen Softwareplattform. " * 8)

    def core(self, system, prompt, json_out, timeout):
        check(threading.current_thread().name == "MainThread",
              "model calls must never run on parallel I/O threads")
        self.model_calls += 1
        if "bereitest eine gruendliche Webrecherche" in system:
            return json.dumps({"steps": [
                {"queries": ['"Mira Solberg" Romane Werke']},
                {"queries": ['"Mira Solberg" Studio Software']}
            ]})
        if "Lead Researcher" in system:
            return '{"stop":true,"followups":[],"new_tasks":[]}'
        if "haeltst Fakten fest" in system:
            match = re.search(r"\[(\d+)\]", prompt)
            number = int(match.group(1)) if match else 0
            if "Romane" in prompt:
                return f"KURZ: Ich habe Romane gefunden.\n- Mira Solberg hat Romane veröffentlicht [{number}]"
            return f"KURZ: Ich habe das Studio gefunden.\n- Mira Solberg entwickelt Software für kreative Projekte [{number}]"
        if "Citation Agent" in system:
            return prompt.split("BERICHT:\n", 1)[1].split("\n\nORIGINALAUSZÜGE:", 1)[0]
        if "Recherchebericht" in system:
            return ("# Mira Solberg\n\n## Zusammenfassung\n\n"
                    "Mira Solberg hat Romane veröffentlicht und entwickelt Software für "
                    "kreative Projekte [1][2].\n\n"
                    "## Tätigkeiten\n\n"
                    "Mira Solberg entwickelt Software für kreative Projekte [2]. "
                    "Mira Solberg hat Romane veröffentlicht [1].")
        return ""

    def write_phase(self):
        self.events.append(("write", "report", []))

    def finish(self, status, report, cited, error):
        self.finished = (status, report, cited, error)


run = {
    "query": "Recherchiere Mira Solberg", "title": "Mira Solberg",
    "steps": ["Finde Romane und Werke.", "Untersuche Studio und Software.",
              "Schreibe einen strukturierten Bericht mit Quellen."],
    "num_ctx": 4096,
}
budget = dr.budget_from({})
check(budget["hybrid_enabled"] == 1 and budget["io_workers"] >= 2, "hybrid default on")
io = IO()
status = hybrid.run_hybrid_research(run, io, budget)
check(status == "done" and io.finished[0] == "done", "hybrid run completes")
check(len(io.sources) == 2, f"both independent workers find primary sources: {io.sources}")
check(set(io.evidence) == {1, 2}, "source excerpts are independently cached")
check(all(io.saved["workers"][i]["notes"] for i in (0, 1)), "isolated worker Map summaries")
check(io.saved["phase"] == "done" and io.saved["depth"] >= 1, "persistent stage checkpoint")
check(io.progresses[-1][2] == 100 and all(
    earlier[2] <= later[2] for earlier, later in zip(io.progresses, io.progresses[1:])),
    "monotonic progress, even on alternate searches")
check(len(io.search_threads) > 0 and "MainThread" not in io.search_threads,
      "searches are performed in a network I/O pool")
check(len(io.fetch_threads) > 0 and "MainThread" not in io.fetch_threads,
      "page reads are performed in a network I/O pool")
check(io.model_calls >= 4, "Lead, isolated Map workers, Reduce and citation review")
check(io.finished[2] == [1, 2], f"only verified sources cited: {io.finished[2]}")
check("Mira Solberg" in io.finished[1], "source-grounded report")
check(not any("system prompt" in str(x).lower() for x in io.saved.values()
              if isinstance(x, str)), "no private model thinking in checkpoint")

# A claimed citation does not pass merely because its number exists.
state = hybrid._new_state(run)
state["sources"] = [{"n": 1, "url": "https://studio.example",
                      "title": "Studio", "domain": "studio.example"}]
state["evidence"] = {"1": "Mira Solberg develops creative software and books. " * 5}
report, nums = hybrid._audit_report(
    "# Title\n\nUnrelated claims about alien planets and extra-terrestrial volcanos [1].\n"
    "Mira Solberg develops creative software [1].\n"
    "Invented unsupported sentence about an unrelated scientist.", state)
check("alien" not in report and "Invented" not in report and nums == [1],
      "citation audit filters unsupported claims and invented references")

# Checkpoint recovery keeps the same evidence IDs and does not re-fetch known
# URLs when the server resumes a previously running, incomplete task.
resume = IO()
resume.saved = copy.deepcopy(io.saved)
resume.saved["phase"] = "reduce"
resume.saved["depth"] = 1
resume.saved["report"] = ""
resume.saved["workers"][0]["status"] = "todo"
resume.saved["workers"][1]["status"] = "todo"
resume_result = hybrid.run_hybrid_research(run, resume, budget)
check(resume_result == "done" and resume.saved["depth"] >= 1,
      "a research job resumes from structured external memory")
check(len(resume.sources) == 0 and resume.saved["sources"] == io.saved["sources"],
      "resuming does not insert duplicate source references")

# Parse CSV/JSON with a fake public HTTP response, and reject redirect-to-local.
class Resp:
    def __init__(self, body, kind, status=200, redirect=""):
        self.body, self.kind, self.status_code = body, kind, status
        self.headers = {"Content-Type": kind}
        if redirect:
            self.headers["Location"] = redirect
    def raise_for_status(self):
        if self.status_code >= 400:
            raise ValueError("status failure")
    def iter_content(self, chunksize):
        yield self.body
    def close(self):
        pass


def fake_get(url, **kw):
    if url.endswith(".csv"):
        return Resp(b"name,value\nJan,10\nFeb,20\n", "text/csv")
    if url.endswith(".json"):
        return Resp(b'{"research": "Mira Solberg"}', "application/json")
    return Resp(b"", "text/plain")


def public_guard(url, cfg):
    return "local target" if "127.0.0.1" in url else None


for url in ("https://safe.example/stats.csv", "https://safe.example/data.json"):
    title, body, end = documents.fetch_document({}, url, public_guard, get=fake_get)
    check(title and body and end == url, "supported structured public document")
try:
    documents.fetch_document({}, "http://127.0.0.1/data.csv", public_guard, get=fake_get)
    check(False, "document reader must reject private network")
except ValueError:
    pass


# The numeric Python adapter never runs model-authored code. Every supplied
# input must appear verbatim in cached source evidence.
numeric = hybrid._new_state(run)
numeric["sources"] = [{"n": 1, "url": "https://data.example/stats.csv",
                       "title": "Statistics", "domain": "data.example"}]
numeric["evidence"] = {"1": "Month,Value\nJanuary,10\nFebruary,20\n"}
plan = {"analysis": {"operation": "mean", "values": [10, 20], "sources": [1]}}
check(hybrid._analysis_values(plan, numeric)["values"] == [10.0, 20.0],
      "numeric inputs must be sourced to the cached document")
check(hybrid._analysis_values(
    {"analysis": {"operation": "mean", "values": [10, 999999], "sources": [1]}},
    numeric) is None, "unsourced values are not executed")
check(hybrid._analysis_values(
    {"analysis": {"operation": "exec", "values": [10, 20], "sources": [1]}},
    numeric) is None, "arbitrary Python code is not an analysis operation")


class Sandbox:
    def __init__(self):
        self.calls, self.events = [], []
    def python_analysis(self, spec):
        self.calls.append(spec)
        return {"value": 15.0, "sparkline": "▁█"}
    def event(self, kind, text, domains):
        self.events.append((kind, text, domains))


sandbox = Sandbox()
hybrid._analyze_with_sandbox(sandbox, plan, numeric)
check(len(sandbox.calls) == 1 and "[1]" in numeric["analysis"][0] and "▁█" in numeric["analysis"][0],
      "only the isolated code worker computes statistics and a data sparkline")

# MCP is optional, public-only, explicitly allowlisted and never an automatic
# way to access credentials or introduce an unverified numbered citation.
import coreai_research_mcp as mcp


class MCPResponse:
    def __init__(self, text, status=200, headers=None, content=None):
        self.text = text
        self.status_code = status
        self.headers = headers or {}
        if content is not None:
            self.content = content


SEARCH_SCHEMA = {"type": "object", "properties": {"query": {"type": "string"}}, "required": ["query"]}
DEFAULT_RESULT = {"content": [{"type": "text", "text": json.dumps([
    {"url": "https://research.example/mira", "title": "Mira Solberg's site", "snippet": "Biographical sources"},
    {"url": "http://127.0.0.1/admin", "title": "Local address"}])}]}
mcp_calls, mcp_args = [], []
mcp_server = {"pages": [[{"name": "search_articles", "inputSchema": SEARCH_SCHEMA}]], "result": DEFAULT_RESULT, "raw": None}


def fake_post(endpoint, **kwargs):
    request = kwargs["json"]
    mcp_calls.append(request["method"])
    if request["method"] == "initialize":
        return MCPResponse(json.dumps({"jsonrpc": "2.0", "id": 1, "result": {
            "protocolVersion": "2025-06-18", "capabilities": {}}}),
            headers={"Mcp-Session-Id": "public-session"})
    if request["method"] == "notifications/initialized":
        return MCPResponse("", status=202)
    if request["method"] == "tools/list":
        cursor = (request.get("params") or {}).get("cursor") or "0"
        page = int(cursor)
        result = {"tools": mcp_server["pages"][page]}
        if page + 1 < len(mcp_server["pages"]):
            result["nextCursor"] = str(page + 1)
        return MCPResponse(json.dumps({"jsonrpc": "2.0", "id": request["id"], "result": result}))
    mcp_args.append(request["params"]["arguments"])
    if mcp_server["raw"] is not None:
        return mcp_server["raw"]
    return MCPResponse(json.dumps({"jsonrpc": "2.0", "id": 2, "result": mcp_server["result"]}))


config = {"STU_DEEP_RESEARCH_MCP_URL": "https://mcp.example/rpc",
          "STU_DEEP_RESEARCH_MCP_READ_TOOL": "search_articles"}
data = mcp.search_public_mcp(config, "Mira Solberg", public_guard, post=fake_post)
check(len(data) == 1 and data[0]["url"] == "https://research.example/mira",
      "MCP output is discovery-only and must reject non-public URLs")
check(mcp_calls == ["initialize", "notifications/initialized", "tools/list", "tools/call"],
      "real MCP handshake includes initialized notification, then the tool list, before tool use")
check(mcp.search_public_mcp({**config, "STU_DEEP_RESEARCH_MCP_READ_TOOL": "delete_user"},
                            "Mira Solberg", public_guard, post=fake_post) == [],
      "write-like MCP tools are never invoked")
check(mcp.search_public_mcp({**config, "STU_DEEP_RESEARCH_MCP_URL": "http://127.0.0.1/mcp"},
                            "Mira Solberg", public_guard, post=fake_post) == [],
      "private/internal MCP URLs are off by default")

# 0.9.32: free public MCP servers, in the shapes they answer with (probed on 25.12.2026). Their tool names
# hold a reading word as one part; each server's required fields and result format must be understood.
for name, ok in [("web_search_exa", True), ("microsoft_docs_search", True), ("aws___search_documentation", True),
                 ("search_cloudflare_documentation", True), ("query-docs", True), ("search", True),
                 ("Find_Docs", True), ("search_" + "a" * 73, True), ("search_" + "a" * 74, False),
                 ("get_and_delete", False), ("execute_query", False), ("deep_researcher_start", False),
                 ("web_search-send", False), ("search_", False), ("_search", False), ("searchengine", False),
                 ("search x", False), ("search_x\nread_y", False)]:
    check(bool(mcp.READ_NAMES.fullmatch(name)) is ok, "MCP tool name rule: " + repr(name))


def mcp_case(tool, pages, result=None, raw=None, query="lifecycle rules"):
    mcp_calls.clear()
    mcp_args.clear()
    mcp_server.update({"pages": pages, "result": result or {}, "raw": raw})
    try:
        return mcp.search_public_mcp({**config, "STU_DEEP_RESEARCH_MCP_READ_TOOL": tool}, query, public_guard,
                                     post=fake_post), ""
    except ValueError as exc:
        return None, str(exc)


exa_tool = {"name": "web_search_exa", "annotations": {"readOnlyHint": True, "destructiveHint": False},
            "inputSchema": {"type": "object", "properties": {"query": {"type": "string"}, "numResults": {"type": "number"},
                            "objective": {"type": "string"}}, "required": ["query", "objective"]}}
exa_text = ("Title: Lifecycle rules guide\nURL: https://docs.example/lifecycle\nPublished: 2026-12-25\nAuthor: N/A\n"
            "Highlights:\nHow lifecycle rules work.\n\nTitle: Local copy\nURL: http://127.0.0.1/copy\nHighlights:\nprivate")
found, why = mcp_case("web_search_exa", [[exa_tool]], {"content": [{"type": "text", "text": exa_text}]})
check(why == "" and [h["url"] for h in found] == ["https://docs.example/lifecycle"] and found[0]["title"] == "Lifecycle rules guide"
      and "How lifecycle rules work." in found[0]["content"]
      and mcp_args == [{"query": "lifecycle rules", "objective": "lifecycle rules"}],
      "Exa: the required objective gets the search words and the plain-text Title/URL blocks are read")
ms_entry = {"title": "Lifecycle management overview", "content": "# Overview", "contentUrl": "https://learn.example/lifecycle"}
found, why = mcp_case("microsoft_docs_search", [[{"name": "microsoft_docs_search", "annotations": {"readOnlyHint": True},
                      "inputSchema": {"type": "object", "properties": {"query": {"type": "string"}}}}]],
                      {"structuredContent": {"results": [ms_entry]},
                       "content": [{"type": "text", "text": json.dumps({"results": [ms_entry]})}]})
check(why == "" and [h["url"] for h in found] == ["https://learn.example/lifecycle"] and found[0]["content"] == "# Overview",
      "Microsoft Learn: the link in contentUrl counts once, from the structured and the text result")
aws_tool = {"name": "aws___search_documentation", "annotations": {"readOnlyHint": True, "destructiveHint": False},
            "inputSchema": {"type": "object", "properties": {"limit": {"type": "integer"}, "search_phrase": {"type": "string"},
                            "topics": {"type": "array"}}, "required": ["search_phrase"]}}
aws_text = json.dumps({"content": {"result": [{"rank_order": 1, "title": "Create lifecycle rule",
                                               "context": "An S3 Lifecycle rule", "url": "https://aws.example/rule"}]}})
found, why = mcp_case("aws___search_documentation", [[{"name": "other_tool"}], [aws_tool]],
                      {"content": [{"type": "text", "text": aws_text}]})
check(why == "" and [h["url"] for h in found] == ["https://aws.example/rule"] and found[0]["content"] == "An S3 Lifecycle rule"
      and mcp_args == [{"search_phrase": "lifecycle rules"}] and mcp_calls.count("tools/list") == 2,
      "AWS: the tool on the second page of the list, its own query field and the nested result list")
found, why = mcp_case("search_web", [[{"name": "search_web", "inputSchema": {"type": "object", "properties": {
                      "objective": {"type": "string"}, "search_queries": {"type": "array", "items": {"type": "string"}}},
                      "required": ["objective", "search_queries"]}}]],
                      {"structuredContent": {"results": [{"url": "https://site.example/a", "title": "A"}]}})
check(why == "" and mcp_args == [{"objective": "lifecycle rules", "search_queries": ["lifecycle rules"]}] and len(found) == 1,
      "a list of search queries gets the search words as its one entry")
sse = ('event: message\ndata: ' + json.dumps({"jsonrpc": "2.0", "id": 2, "result": {"content": [{"type": "text", "text":
       "Title: Caf\u00e9 Rheingold \u2013 Karte\nURL: https://cafe.example/karte"}]}}, ensure_ascii=False) + '\n\n')
found, why = mcp_case("search_articles", [[{"name": "search_articles", "inputSchema": SEARCH_SCHEMA}]],
                      raw=MCPResponse(sse.encode("utf-8").decode("latin-1"), content=sse.encode("utf-8")))
check(why == "" and found and found[0]["title"] == "Caf\u00e9 Rheingold \u2013 Karte",
      "an event-stream reply without a charset is read as UTF-8")
for tool, pages, result, reason in [
        ("web_search_exa", [[{**exa_tool, "annotations": {"readOnlyHint": False}}]], {}, "mcp_tool_not_read_only"),
        ("web_search_exa", [[{**exa_tool, "annotations": {"destructiveHint": True}}]], {}, "mcp_tool_not_read_only"),
        ("web_fetch_exa", [[{"name": "web_fetch_exa", "inputSchema": {"type": "object", "properties": {"urls": {"type": "array"}},
                            "required": ["urls"]}}]], {}, "mcp_tool_needs_other_arguments"),
        ("read_wiki_contents", [[{"name": "read_wiki_contents", "inputSchema": {"type": "object", "properties": {
                                 "repoName": {"type": "string"}}, "required": ["repoName"]}}]], {}, "mcp_tool_needs_other_arguments"),
        ("search_wiki", [[{"name": "search_wiki", "inputSchema": {"type": "object", "properties": {"query": {"type": "string"},
                          "repoName": {"type": "string"}}, "required": ["query", "repoName"]}}]], {}, "mcp_tool_needs_other_arguments"),
        ("search_articles", [[{"name": "search_other", "inputSchema": SEARCH_SCHEMA}]], {}, "mcp_tool_not_listed"),
        ("search_articles", [[{"name": "search_articles", "inputSchema": SEARCH_SCHEMA}]],
         {"isError": True, "content": [{"type": "text", "text": "Please set your API key."}]}, "mcp_tool_reported_error")]:
    found, why = mcp_case(tool, pages, result)
    check(found is None and why == reason and (reason == "mcp_tool_reported_error" or "tools/call" not in mcp_calls),
          "a tool that cannot be called safely is refused with its reason: " + tool + " " + reason)

# Fresh reports and a crash-after-final-checkpoint both complete idempotently.
finished_state = copy.deepcopy(io.saved)
finished_state["phase"] = "done"
finished_state["report"] = io.finished[1]
finished_state["citations"] = io.finished[2]
recovered = IO()
recovered.saved = finished_state
check(hybrid.run_hybrid_research(run, recovered, budget) == "done" and
      recovered.model_calls == 0 and recovered.finished[2] == io.finished[2],
      "final checkpoint resumes without repeating model work")


print("CoreAI hybrid Deep Research: Lead, Map/Reduce, IO concurrency, memory, citation audit and documents OK")
