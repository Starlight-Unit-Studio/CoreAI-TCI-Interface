"""OOXML custom XML receipt with a logical-part hash, preserving document content."""
from __future__ import annotations

import io
import json
import zipfile
import xml.etree.ElementTree as ET
from .receipts import canonical, make_receipt, verify_receipt

PART = 'customXml/coreai-origin.xml'
RELS = 'word/_rels/document.xml.rels'
CT = '[Content_Types].xml'
CT_NS = 'http://schemas.openxmlformats.org/package/2006/content-types'
REL_NS = 'http://schemas.openxmlformats.org/package/2006/relationships'
REL_TYPE = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/customXml'
TARGET = '../customXml/coreai-origin.xml'


def read_parts(data: bytes) -> dict:
    with zipfile.ZipFile(io.BytesIO(data)) as archive:
        infos = archive.infolist()
        if len(infos) > 2048 or len({i.filename for i in infos}) != len(infos) or sum(i.file_size for i in infos) > 100*1024*1024:
            raise ValueError('origin_document_limits')
        parts = {}
        for info in infos:
            if info.is_dir():
                continue
            if info.flag_bits & 1 or info.filename.startswith('/') or '..' in info.filename.split('/'):
                raise ValueError('origin_document_path')
            parts[info.filename] = archive.read(info)
    if CT not in parts or 'word/document.xml' not in parts:
        raise ValueError('origin_not_docx')
    return parts


def unsigned_content(parts: dict) -> bytes:
    """Hash every logical part, including relationships, excluding only our own credential."""
    import hashlib
    entries = []
    for name in sorted(parts):
        if name == PART:
            continue
        data = parts[name]
        if name in (CT, RELS):
            root = ET.fromstring(data)
            for child in list(root):
                ours = (name == CT and child.tag == '{'+CT_NS+'}Override' and child.get('PartName') == '/'+PART)
                ours |= (name == RELS and child.tag == '{'+REL_NS+'}Relationship'
                         and child.get('Target') == TARGET and child.get('Type') == REL_TYPE)
                if ours:
                    root.remove(child)
            if name == RELS and len(root) == 0:
                continue
            data = ET.canonicalize(ET.tostring(root, encoding='unicode'), rewrite_prefixes=True).encode('utf-8')
        entries.append([name, hashlib.sha256(data).hexdigest()])
    return canonical(entries)


def mark_docx(data: bytes, kind: str, version: str, credentials) -> bytes:
    parts = read_parts(data)
    if PART in parts or b'<!DOCTYPE' in parts[CT] or b'<!ENTITY' in parts[CT]:
        raise ValueError('origin_document_existing_or_unsafe')
    receipt = make_receipt(unsigned_content(parts), kind, version, credentials)
    root = ET.Element('{urn:coreai:content-origin:1}receipt')
    root.text = canonical(receipt).decode('ascii')
    parts[PART] = ET.tostring(root, encoding='utf-8', xml_declaration=True)
    types = ET.fromstring(parts[CT])
    ET.SubElement(types, '{'+CT_NS+'}Override', {'PartName':'/'+PART,'ContentType':'application/xml'})
    parts[CT] = ET.tostring(types, encoding='utf-8', xml_declaration=True)
    rels = ET.fromstring(parts[RELS]) if RELS in parts else ET.Element('{'+REL_NS+'}Relationships')
    if any(c.get('Id') == 'rIdCoreAIOrigin' or c.get('Target') == TARGET for c in rels):
        raise ValueError('origin_document_relationship_conflict')
    ET.SubElement(rels, '{'+REL_NS+'}Relationship', {'Id':'rIdCoreAIOrigin','Type':REL_TYPE,'Target':TARGET})
    parts[RELS] = ET.tostring(rels, encoding='utf-8', xml_declaration=True)
    out = io.BytesIO()
    with zipfile.ZipFile(out, 'w', compression=zipfile.ZIP_DEFLATED) as archive:
        for name, value in parts.items():
            archive.writestr(name, value)
    marked = out.getvalue()
    if not verify_docx(marked)['valid']:
        raise ValueError('origin_document_verification')
    return marked


def verify_docx(data: bytes) -> dict:
    try:
        parts = read_parts(data)
        if PART not in parts:
            return {'marked':False,'valid':False,'status':'not_found','method':'CoreAI signed receipt'}
        receipt = json.loads(ET.fromstring(parts[PART]).text or '')
        return verify_receipt(unsigned_content(parts), receipt)
    except Exception:
        return {'marked':True,'valid':False,'status':'invalid','method':'CoreAI signed receipt'}
