<?php
// Explicitly reviewed initial classifications; reuse alone does not imply Function.
return static function (mysqli $conn): void {
    $classifications = json_decode(file_get_contents(__DIR__ . '/project-classifications.json'), true, 512, JSON_THROW_ON_ERROR);
    $update = $conn->prepare('UPDATE FbProject SET Classification = ? WHERE Guid = ?');
    foreach ($classifications as $guid => $project) {
        $classification = $project['Classification'];
        $update->bind_param('ss', $classification, $guid);
        $update->execute();
    }
};
