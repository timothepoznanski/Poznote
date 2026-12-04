"""Templates reachable from MCP (issue #1364).

Before this, GET /api/v1/notes/templates existed but no tool reached it, so
an agent could only use a template whose note id it already knew.
"""

from unittest.mock import MagicMock, patch

import json

from poznote_mcp.client import PoznoteClient
from poznote_mcp import server


def _mock_response(payload):
    response = MagicMock()
    response.raise_for_status.return_value = None
    response.json.return_value = payload
    response.status_code = 200
    return response


@patch("poznote_mcp.client.httpx.Client")
def test_list_templates_calls_the_templates_endpoint(mock_client_cls):
    http_client = MagicMock()
    http_client.get.return_value = _mock_response(
        {"success": True, "notes": [{"id": 7, "heading": "Meeting", "type": "markdown"}]}
    )
    mock_client_cls.return_value = http_client

    client = PoznoteClient(base_url="http://example.test/api/v1", service_token="secret-token")
    notes = client.list_templates(workspace="Demo")

    args, kwargs = http_client.get.call_args
    assert args[0] == "/notes/templates"
    assert kwargs["params"] == {"workspace": "Demo"}
    assert notes[0]["id"] == 7


def test_list_templates_tool_formats_the_result():
    client = MagicMock()
    client.list_templates.return_value = [
        {"id": 7, "heading": "Meeting", "type": "markdown", "workspace": "Demo", "folder_id": 3}
    ]

    with patch.object(server, "_get_client_or_error", return_value=(client, None)):
        payload = json.loads(server.list_templates(workspace="Demo"))

    assert payload["count"] == 1
    assert payload["workspace"] == "Demo"
    assert payload["templates"][0] == {
        "id": 7,
        "title": "Meeting",
        "note_type": "markdown",
        "workspace": "Demo",
        "folder_id": 3,
    }


def test_create_note_from_template_copies_its_content_and_format():
    client = MagicMock()
    client.get_note.return_value = {"id": 7, "heading": "Meeting", "type": "markdown", "content": "# Agenda\n"}
    client.create_note.return_value = {"id": 42}

    with patch.object(server, "_get_client_or_error", return_value=(client, None)):
        payload = json.loads(server.create_note(title="Monday", from_template_id=7, workspace="Demo"))

    assert payload["success"] is True
    _, kwargs = client.create_note.call_args
    assert kwargs["content"] == "# Agenda\n"
    assert kwargs["note_type"] == "markdown"


def test_create_note_appends_its_own_content_after_the_template():
    client = MagicMock()
    client.get_note.return_value = {"id": 7, "heading": "Meeting", "type": "markdown", "content": "# Agenda\n"}
    client.create_note.return_value = {"id": 42}

    with patch.object(server, "_get_client_or_error", return_value=(client, None)):
        server.create_note(title="Monday", content="Notes", from_template_id=7)

    _, kwargs = client.create_note.call_args
    assert kwargs["content"] == "# Agenda\nNotes"


def test_create_note_reports_a_missing_template():
    client = MagicMock()
    client.get_note.return_value = None

    with patch.object(server, "_get_client_or_error", return_value=(client, None)):
        payload = json.loads(server.create_note(title="Monday", from_template_id=999))

    assert "not found" in payload["error"]
    client.create_note.assert_not_called()


def test_create_note_still_requires_content_without_a_template():
    client = MagicMock()

    with patch.object(server, "_get_client_or_error", return_value=(client, None)):
        payload = json.loads(server.create_note(title="Monday"))

    assert "content is required" in payload["error"]
    client.create_note.assert_not_called()


def test_a_template_cannot_start_a_tasklist():
    """A template is text; pasted into a tasklist it would be invalid JSON."""
    client = MagicMock()
    client.get_note.return_value = {"id": 7, "heading": "T", "type": "markdown", "content": "# Agenda"}

    with patch.object(server, "_get_client_or_error", return_value=(client, None)):
        payload = json.loads(server.create_note(title="Monday", from_template_id=7, note_type="tasklist"))

    assert "cannot start a tasklist" in payload["error"]
    client.create_note.assert_not_called()


def test_an_old_note_type_from_a_template_still_gives_a_markdown_note():
    """The template is Markdown; asked for the old rich-text type, the note
    must not be created as HTML for the API to convert its Markdown."""
    client = MagicMock()
    client.list_workspaces.return_value = [{"name": "Poznote"}]
    client.get_note.return_value = {"id": 7, "heading": "T", "type": "markdown", "content": "# Agenda\n"}
    client.create_note.return_value = {"id": 42}

    with patch.object(server, "_get_client_or_error", return_value=(client, None)):
        server.create_note(title="Monday", from_template_id=7, note_type="note")

    _, kwargs = client.create_note.call_args
    assert kwargs["content"] == "# Agenda\n"
    assert kwargs["note_type"] == "markdown"


def test_markdown_added_after_a_template_starts_on_its_own_line():
    client = MagicMock()
    client.list_workspaces.return_value = [{"name": "Poznote"}]
    client.get_note.return_value = {"id": 7, "heading": "T", "type": "markdown", "content": "## Notes"}
    client.create_note.return_value = {"id": 42}

    with patch.object(server, "_get_client_or_error", return_value=(client, None)):
        server.create_note(title="Monday", from_template_id=7, content="- first point")

    _, kwargs = client.create_note.call_args
    assert kwargs["content"] == "## Notes\n\n- first point"


def test_a_new_note_is_markdown_by_default():
    client = MagicMock()
    client.list_workspaces.return_value = [{"name": "Poznote"}]
    client.create_note.return_value = {"id": 42}

    with patch.object(server, "_get_client_or_error", return_value=(client, None)):
        server.create_note(title="Monday", content="# Agenda")

    _, kwargs = client.create_note.call_args
    assert kwargs["note_type"] == "markdown"


def test_the_old_rich_text_type_is_passed_on_for_the_api_to_convert():
    """An agent working from an older tool description may still send HTML
    with note_type="note"; the API turns that HTML into Markdown."""
    client = MagicMock()
    client.list_workspaces.return_value = [{"name": "Poznote"}]
    client.create_note.return_value = {"id": 42}

    with patch.object(server, "_get_client_or_error", return_value=(client, None)):
        server.create_note(title="Monday", content="<p>Agenda</p>", note_type="html")

    _, kwargs = client.create_note.call_args
    assert kwargs["note_type"] == "html"
