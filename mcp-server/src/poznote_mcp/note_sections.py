"""Addressing a note's sections by heading, for issue #1736.

Pure text work, like note_text: the tools in server.py do the HTTP around it.

Every text note is Markdown, and headings follow what Poznote's own parser
renders and nothing more (src/public/js/markdown-parser.js): ATX headings, up
to three spaces of indentation, a space after the hashes, and ``` fences whose
contents are not scanned. No setext headings, because the app does not render
them either, and an outline must not promise a section the user cannot see.
"""

from __future__ import annotations

import re
from typing import Any, Optional

from .note_text import merge_append

# Poznote's own heading and fence rules, kept identical on purpose.
_MD_HEADING = re.compile(r"^ {0,3}(#{1,6})\s+(.+)$")
_MD_FENCE = re.compile(r"^\s*```")

# How many headings an error message lists before it stops.
_MAX_LISTED = 30


def normalize_heading(text: str) -> str:
    """The form two headings are compared in: case and spacing do not count."""
    return re.sub(r"\s+", " ", (text or "").strip()).casefold()


def _outline_markdown(content: str) -> list[dict[str, Any]]:
    sections: list[dict[str, Any]] = []
    offset = 0
    in_fence = False

    for line in content.splitlines(keepends=True):
        bare = line.rstrip("\n")
        if _MD_FENCE.match(bare):
            in_fence = not in_fence
        elif not in_fence:
            match = _MD_HEADING.match(bare)
            if match:
                title = match.group(2).strip()
                # A closing run of hashes is decoration, not part of the title.
                title = re.sub(r"\s*#+$", "", title).strip()
                sections.append({
                    "level": len(match.group(1)),
                    "heading": title,
                    "offset": offset,
                    "body_offset": offset + len(line),
                })
        offset += len(line)

    return sections


def _replace_markdown(content: str, section: dict[str, Any], body: str, mode: str) -> str:
    head = content[: section["body_offset"]]
    if head and not head.endswith("\n"):
        head += "\n"
    tail = content[section["end"]:]

    if mode == "append":
        existing = content[section["body_offset"]:section["end"]]
        middle = merge_append(existing, body)
    else:
        text = body.strip("\n")
        middle = ("\n" + text + "\n") if text.strip() else ""

    if tail and not middle.endswith("\n\n"):
        middle = middle.rstrip("\n") + "\n\n" if middle.strip() else "\n"
    return head + middle + tail


def _create_markdown(content: str, heading: str, body: str, level: int) -> str:
    block = "#" * level + " " + heading.strip()
    text = body.strip("\n")
    if text.strip():
        block += "\n\n" + text
    return merge_append(content, block)


def outline(content: str) -> list[dict[str, Any]]:
    """Every heading of the note, each with where its section ends.

    A section runs from its heading to the next heading of the same level or
    higher, so a subsection stays inside its parent instead of cutting it
    short.
    """
    sections = _outline_markdown(content)

    total = len(content)
    for index, section in enumerate(sections):
        end = total
        for other in sections[index + 1:]:
            if other["level"] <= section["level"]:
                end = other["offset"]
                break
        section["end"] = end
        section["length"] = end - section["offset"]
    return sections


def locate_section(
    sections: list[dict[str, Any]],
    heading: str,
    occurrence: Optional[int] = None,
) -> tuple[Optional[dict[str, Any]], Optional[dict[str, Any]]]:
    """The one section that heading names, or an error payload saying why not.

    Several headings of the same name are never resolved by taking the first:
    in a note of a thousand lines, "Notes" can appear six times, and the
    caller is the only one who knows which one it meant.
    """
    wanted = normalize_heading(heading)
    if not wanted:
        return None, {
            "success": False,
            "error": "heading_required",
            "message": "heading must be the text of a heading in the note.",
        }

    matches = [s for s in sections if normalize_heading(s["heading"]) == wanted]

    if not matches:
        return None, {
            "success": False,
            "error": "heading_not_found",
            "message": (
                f"No heading reads {heading!r} in this note. Headings are matched on "
                "their text, ignoring case and extra spaces."
            ),
            "headings": [
                {"level": s["level"], "heading": s["heading"], "offset": s["offset"]}
                for s in sections[:_MAX_LISTED]
            ],
            "headings_total": len(sections),
        }

    if len(matches) > 1 and occurrence is None:
        return None, {
            "success": False,
            "error": "heading_ambiguous",
            "message": (
                f"{len(matches)} headings read {heading!r} in this note. Pass occurrence "
                "(1 for the first) to say which one, or edit it with replace_in_note."
            ),
            "candidates": [
                {
                    "occurrence": i + 1,
                    "level": s["level"],
                    "offset": s["offset"],
                    "length": s["length"],
                }
                for i, s in enumerate(matches)
            ],
        }

    index = 0 if occurrence is None else int(occurrence) - 1
    if index < 0 or index >= len(matches):
        return None, {
            "success": False,
            "error": "occurrence_out_of_range",
            "message": f"occurrence must be between 1 and {len(matches)} for this heading.",
        }

    return matches[index], None


def replace_section(
    content: str,
    heading: str,
    body: str,
    mode: str = "replace",
    occurrence: Optional[int] = None,
    create_if_missing: bool = False,
    level: int = 2,
) -> tuple[Optional[str], Optional[dict[str, Any]]]:
    """The note's new content with one section replaced or added to.

    The heading line itself always survives a replace: an agent that picks the
    wrong mode loses the text under a heading, never the heading, and the
    section it was aiming at is still there to correct.
    """
    if mode not in {"replace", "append"}:
        return None, {
            "success": False,
            "error": "bad_mode",
            "message": "mode must be 'replace' or 'append'.",
        }

    sections = outline(content)
    section, failure = locate_section(sections, heading, occurrence)

    if failure is not None:
        if failure["error"] == "heading_not_found" and create_if_missing:
            wanted_level = max(1, min(6, int(level or 2)))
            return _create_markdown(content, heading, body, wanted_level), None
        return None, failure

    assert section is not None
    return _replace_markdown(content, section, body, mode), None
