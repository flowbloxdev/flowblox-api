<?php
declare(strict_types=1);
require_once __DIR__ . '/DatabaseFixture.php';
require_once __DIR__ . '/ArchiveFixture.php';

final class SubflowFixture extends DatabaseFixture
{
    public function setUp(): void
    {
        parent::setUp();
        require_once $this->root . '/api/helpers/project_dependencies.php';
        $this->db->query("INSERT INTO FbUsers (UserID,UserName,EMail,Password,Status,CreatedAt,UpdatedAt)
            VALUES (1,'owner','owner@example.invalid','fixture','Confirmed',NOW(),NOW()),
                   (2,'other','other@example.invalid','fixture','Confirmed',NOW(),NOW())");
        for ($id = 1; $id <= 4; $id++) {
            $guid = str_repeat((string)$id, 32);
            $owner = $id === 4 ? 2 : 1;
            $content = self::archiveFor([]);
            $name = 'Fixture ' . $id;
            $query = $this->db->prepare("INSERT INTO FbProject
                (ProjectID,Guid,Name,Description,Visibility,Content,CreatedBy,CreatedAt,UpdatedAt)
                VALUES (?,?,?,'fixture',0,?,?,NOW(),NOW())");
            $query->bind_param('isssi', $id, $guid, $name, $content, $owner);
            $query->execute();
        }
    }

    public static function archiveFor(array $references, ?string $localFile = null): string
    {
        $blocks = [];
        foreach ($references as $reference) {
            $blocks[] = [
                '$type' => 'FlowBlox.Core.Models.FlowBlocks.ExecuteProjectFlowBlock, FlowBlox.Core',
                'ProjectSpaceGuid' => $reference['Guid'],
                'ProjectSpaceVersion' => $reference['Version'],
            ];
        }
        if ($localFile !== null) {
            $blocks[] = [
                '$type' => 'FlowBlox.Core.Models.FlowBlocks.ExecuteProjectFlowBlock, FlowBlox.Core',
                'ProjectFile' => $localFile,
            ];
        }
        return ArchiveFixture::create([
            'project_file.json' => json_encode(['FlowBlocks' => ['$values' => $blocks]]),
        ]);
    }

    public static function child(): array
    {
        return ['Guid' => str_repeat('2', 32), 'Version' => 0];
    }

    public function saveReferences(int $id, array $references): void
    {
        $this->db->begin_transaction();
        try {
            $content = self::archiveFor($references);
            $query = $this->db->prepare('UPDATE FbProject SET Content=? WHERE ProjectID=?');
            $query->bind_param('si', $content, $id);
            $query->execute();
            fb_syncProjectDependencies($this->db, $id, $references);
            fb_validateProjectDependencies($this->db, $id, 1);
            $this->db->commit();
        } catch (Throwable $error) {
            $this->db->rollback();
            throw $error;
        }
    }

    public function setVisibility(int $id, int $visibility): void
    {
        $this->db->begin_transaction();
        try {
            $query = $this->db->prepare('UPDATE FbProject SET Visibility=? WHERE ProjectID=?');
            $query->bind_param('ii', $visibility, $id);
            $query->execute();
            fb_validateProjectDependencies($this->db, $id, 1);
            $this->db->commit();
        } catch (Throwable $error) {
            $this->db->rollback();
            throw $error;
        }
    }

    public function publishParentAndChild(): void
    {
        $this->setVisibility(2, 1);
        $this->saveReferences(1, [self::child()]);
        $this->setVisibility(1, 1);
    }

    public function snapshotParent(): void
    {
        $this->db->query("INSERT INTO FbProjectVersion
            (ProjectID,VersionNumber,Comment,Content,CreatedBy,CreatedAt)
            SELECT ProjectID,1,'fixture',Content,CreatedBy,NOW() FROM FbProject WHERE ProjectID=1");
        fb_syncProjectDependencies($this->db, 1, [self::child()], 1);
    }
}
