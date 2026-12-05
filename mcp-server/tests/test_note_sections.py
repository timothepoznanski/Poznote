"""Section addressing by heading (issue #1736, second half).

The risk here is not that a section is missed, it is that the wrong range of
a long note gets overwritten: a heading inside a code fence, a heading that
appears twice, a subsection swallowed or cut short. Each of those has a test.
"""

import json
from unittest.mock import MagicMock, patch

from poznote_mcp import note_sections, server


MD = (
    "# Project\n"
    "\n"
    "Intro line.\n"
    "\n"
    "## Status\n"
    "\n"
    "Running.\n"
    "\n"
    "### Detail\n"
    "\n"
    "Deeper.\n"
    "\n"
    "## Notes\n"
    "\n"
    "Last words.\n"
)


def _by_heading(sections, text):
    return next(s for s in sections if s["heading"] == text)


# =============================================================================
# Markdown outline
# =============================================================================

def test_markdown_headings_are_listed_with_their_levels():
    sections = note_sections.outline(MD)

    assert [(s["level"], s["heading"]) for s in sections] == [
        (1, "Project"),
        (2, "Status"),
        (3, "Detail"),
        (2, "Notes"),
    ]


def test_an_offset_points_at_the_heading_line():
    sections = note_sections.outline(MD)
    status = _by_heading(sections, "Status")

    assert MD[status["offset"]:].startswith("## Status\n")
    assert MD[status["body_offset"]:].startswith("\nRunning.")


def test_a_section_stops_at_the_next_heading_of_its_level_or_above():
    sections = note_sections.outline(MD)
    status = _by_heading(sections, "Status")

    # Its subsection travels with it; the next "##" ends it.
    body = MD[status["offset"]:status["end"]]
    assert "Running." in body and "Deeper." in body
    assert "Last words." not in body
    assert MD[status["end"]:].startswith("## Notes")


def test_the_last_section_runs_to_the_end_of_the_note():
    sections = note_sections.outline(MD)

    assert _by_heading(sections, "Notes")["end"] == len(MD)


def test_a_heading_inside_a_code_fence_is_not_a_heading():
    content = "# Real\n\n```\n# Not a heading\n```\n\n## Also real\n"
    sections = note_sections.outline(content)

    assert [s["heading"] for s in sections] == ["Real", "Also real"]


def test_closing_hashes_are_decoration():
    sections = note_sections.outline("## Tidy ##\n")

    assert sections[0]["heading"] == "Tidy"


def test_four_spaces_of_indentation_is_code_not_a_heading():
    sections = note_sections.outline("   ### Three\n    #### Four\n")

    assert [s["heading"] for s in sections] == ["Three"]


def test_a_hash_without_a_space_is_not_a_heading():
    assert note_sections.outline("#NotAHeading\n") == []


# =============================================================================
# Markdown edits
# =============================================================================

def test_replacing_a_section_keeps_its_heading_and_its_neighbours():
    new, failure = note_sections.replace_section(MD, "Status", "Stalled.")

    assert failure is None
    assert "## Status\n\nStalled.\n\n## Notes" in new
    assert "# Project\n\nIntro line." in new
    assert "Last words." in new
    # The subsection belonged to the section, so it went with it.
    assert "Deeper." not in new


def test_appending_to_a_section_lands_before_the_next_heading():
    new, failure = note_sections.replace_section(
        MD, "Status", "- 12:40 still running", mode="append"
    )

    assert failure is None
    assert "Deeper.\n\n- 12:40 still running\n\n## Notes" in new
    assert "Running." in new


def test_replacing_the_last_section_keeps_the_file_tidy():
    new, _ = note_sections.replace_section(MD, "Notes", "Nothing to add.")

    assert new.endswith("## Notes\n\nNothing to add.\n")


def test_an_empty_body_empties_the_section_without_eating_the_next_heading():
    new, _ = note_sections.replace_section(MD, "Status", "")

    assert "## Status\n\n## Notes" in new


def test_a_missing_heading_is_refused_and_the_real_ones_are_listed():
    new, failure = note_sections.replace_section(MD, "Budget", "x")

    assert new is None
    assert failure["error"] == "heading_not_found"
    assert [h["heading"] for h in failure["headings"]] == [
        "Project", "Status", "Detail", "Notes",
    ]


def test_create_if_missing_opens_the_section_at_the_end():
    new, failure = note_sections.replace_section(
        MD, "Budget", "Nothing spent.", create_if_missing=True, level=2
    )

    assert failure is None
    assert new.endswith("## Budget\n\nNothing spent.\n")
    assert "Last words." in new


def test_two_headings_with_the_same_text_are_refused_not_guessed():
    content = "## Notes\n\nfirst\n\n# Other\n\n## Notes\n\nsecond\n"
    new, failure = note_sections.replace_section(content, "Notes", "x")

    assert new is None
    assert failure["error"] == "heading_ambiguous"
    assert [c["occurrence"] for c in failure["candidates"]] == [1, 2]


def test_occurrence_picks_one_of_them():
    content = "## Notes\n\nfirst\n\n# Other\n\n## Notes\n\nsecond\n"
    new, failure = note_sections.replace_section(
        content, "Notes", "replaced", occurrence=2
    )

    assert failure is None
    assert "## Notes\n\nfirst\n" in new
    assert new.endswith("## Notes\n\nreplaced\n")


def test_matching_ignores_case_and_extra_spaces():
    new, failure = note_sections.replace_section(MD, "  stATUS  ", "Fine.")

    assert failure is None
    assert "## Status\n\nFine." in new


def test_an_unknown_mode_is_refused():
    new, failure = note_sections.replace_section(MD, "Status", "x", mode="prepend")

    assert new is None
    assert failure["error"] == "bad_mode"


# =============================================================================
# The tools
# =============================================================================

def _note(content, note_type="markdown", version="v1"):
    return {
        "id": 7,
        "heading": "Project",
        "type": note_type,
        "content": content,
        "tags": "",
        "folder": None,
        "updated": "2026-11-06 10:00:00",
        "created": "2026-01-01 10:00:00",
        "version": version,
    }


def test_get_note_outline_returns_the_plan_and_the_version_its_offsets_belong_to():
    client = MagicMock()
    client.get_note.return_value = _note(MD)

    with patch.object(server, "_get_client_or_error", return_value=(client, None)):
        payload = json.loads(server.get_note_outline(7))

    assert payload["count"] == 4
    assert payload["version"] == "v1"
    assert payload["length"] == len(MD)
    assert payload["headings"][1]["heading"] == "Status"
    # The plan is cheap on purpose: no content comes back with it.
    assert "content" not in payload


def test_get_note_outline_refuses_a_task_list():
    client = MagicMock()
    client.get_note.return_value = _note("[]", note_type="tasklist")

    with patch.object(server, "_get_client_or_error", return_value=(client, None)):
        payload = json.loads(server.get_note_outline(7))

    assert payload["error"] == "unsupported_note_type"


def test_replace_section_writes_the_whole_note_back_once():
    client = MagicMock()
    client.get_note.return_value = _note(MD)
    client.update_note.return_value = {"id": 7, "version": "v2"}

    with patch.object(server, "_get_client_or_error", return_value=(client, None)):
        payload = json.loads(server.replace_section(7, heading="Status", content="Stalled."))

    _, kwargs = client.update_note.call_args
    assert "## Status\n\nStalled.\n\n## Notes" in kwargs["content"]
    assert kwargs["if_version"] == "v1"
    assert payload["success"] is True


def test_replace_section_finds_the_heading_again_after_a_conflict():
    """The offsets read before the conflict are void; the retry must re-locate."""
    client = MagicMock()
    client.get_note.return_value = _note("## Status\n\nold\n")
    moved = "# Added by someone else\n\nlots of new text\n\n## Status\n\nold\n"
    client.update_note.side_effect = [
        {"code": "version_conflict", "current": {"version": "v9", "content": moved}},
        {"id": 7, "version": "v10"},
    ]

    with patch.object(server, "_get_client_or_error", return_value=(client, None)):
        payload = json.loads(server.replace_section(7, heading="Status", content="new"))

    _, kwargs = client.update_note.call_args
    assert kwargs["content"] == "# Added by someone else\n\nlots of new text\n\n## Status\n\nnew\n"
    assert payload["attempts"] == 2


def test_an_ambiguous_heading_stops_before_the_write():
    client = MagicMock()
    client.get_note.return_value = _note("## Notes\n\na\n\n# X\n\n## Notes\n\nb\n")

    with patch.object(server, "_get_client_or_error", return_value=(client, None)):
        payload = json.loads(server.replace_section(7, heading="Notes", content="x"))

    assert payload["error"] == "heading_ambiguous"
    client.update_note.assert_not_called()


def test_replace_section_is_classified_as_a_write_that_overwrites():
    assert server.TOOL_SCOPES["replace_section"] == "write"
    assert server.TOOL_SCOPES["get_note_outline"] == "read"
    assert "replace_section" in server.DESTRUCTIVE_TOOLS
    assert "get_note_outline" not in server.DESTRUCTIVE_TOOLS


def test_a_formatted_heading_reads_as_the_note_shows_it():
    # Issue #1857: the 7.0 conversion writes underline and colours as inline
    # HTML, and the outline must not show the tags.
    content = (
        "# <u>Intro</u>\n\ntext\n\n"
        '## <span style="color: red;">Ref</span> \\[1\\] `<b>` ==hi==\n\nbody\n\n'
        "## Plain\n"
    )
    sections = note_sections.outline(content)

    assert [s["heading"] for s in sections] == ["Intro", "Ref [1] <b> hi", "Plain"]
    assert sections[0]["heading_source"] == "<u>Intro</u>"
    assert "heading_source" not in sections[2]


def test_a_formatted_heading_is_found_by_its_text_or_its_source():
    sections = note_sections.outline("# <u>Intro</u>\n\ntext\n")

    for wanted in ("intro", "<u>Intro</u>"):
        section, failure = note_sections.locate_section(sections, wanted)
        assert failure is None
        assert section["offset"] == 0
