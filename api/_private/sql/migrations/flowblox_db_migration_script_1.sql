-- Classification defaults are explicit; usage is derived from current project content.
SET @fb_sql = IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='FbProject' AND COLUMN_NAME='Classification'),
    'SELECT 1', 'ALTER TABLE FbProject ADD COLUMN Classification VARCHAR(16) NOT NULL DEFAULT ''Standard''');
PREPARE fb_statement FROM @fb_sql;
EXECUTE fb_statement;
DEALLOCATE PREPARE fb_statement;
CREATE TABLE IF NOT EXISTS FbProjectUsage (
    SourceProjectID INT NOT NULL,
    TargetProjectGuid VARCHAR(32) NOT NULL,
    TargetProjectID INT NULL,
    PRIMARY KEY (SourceProjectID, TargetProjectGuid),
    KEY IX_FbProjectUsage_Target (TargetProjectID),
    CONSTRAINT FK_FbProjectUsage_Source FOREIGN KEY (SourceProjectID) REFERENCES FbProject(ProjectID) ON DELETE CASCADE,
    CONSTRAINT FK_FbProjectUsage_Target FOREIGN KEY (TargetProjectID) REFERENCES FbProject(ProjectID) ON DELETE SET NULL
);
