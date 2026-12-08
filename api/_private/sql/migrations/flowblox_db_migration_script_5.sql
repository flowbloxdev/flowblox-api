-- Metadata-only dependency graph, retaining the exact references of stable snapshots.
CREATE TABLE IF NOT EXISTS FbProjectDependency (
    SourceProjectID INT NOT NULL,
    SourceVersionNumber INT NOT NULL DEFAULT 0,
    TargetProjectGuid VARCHAR(32) NOT NULL,
    TargetVersionNumber INT NOT NULL DEFAULT 0,
    PRIMARY KEY (SourceProjectID, SourceVersionNumber, TargetProjectGuid, TargetVersionNumber),
    KEY IX_FbProjectDependency_Target (TargetProjectGuid),
    CONSTRAINT FK_FbProjectDependency_Source FOREIGN KEY (SourceProjectID) REFERENCES FbProject(ProjectID) ON DELETE CASCADE
);
