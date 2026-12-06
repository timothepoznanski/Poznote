<?php
lib('workspaces');

// Deleting a workspace deletes the settings named after it (opacity of its
// background, speed dial boards), and only those: a key of "Team_B" also
// starts with "background_opacity_Team".

test('the settings of a deleted workspace, not those of a workspace whose name extends it', function () {
    $keys = [
        'background_opacity_Team', 'speed_dial_boards_Team', 'speed_dial_background_opacity_Team',
        'speed_dial_background_opacity_Team_projects', 'speed_dial_background_opacity_Team_B',
        'speed_dial_background_opacity_Team_B_ideas', 'background_opacity_Team_B', 'speed_dial_boards_Teams',
        'background_opacity::Team', 'theme',
    ];
    assertSame(
        ['background_opacity_Team', 'speed_dial_boards_Team', 'speed_dial_background_opacity_Team', 'speed_dial_background_opacity_Team_projects'],
        poznoteWorkspaceSettingKeys($keys, 'Team', ['Poznote', 'Team_B'])
    );
    // Once Team_B is gone too, its keys are its own and no longer protected
    assertContains('speed_dial_background_opacity_Team_B_ideas', implode(',', poznoteWorkspaceSettingKeys($keys, 'Team_B', ['Poznote'])));
});
