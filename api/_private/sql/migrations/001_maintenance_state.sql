CREATE TABLE IF NOT EXISTS FbMaintenanceState (
    JobName VARCHAR(64) NOT NULL,
    LastAttemptAt DATETIME NOT NULL,
    LastSuccessAt DATETIME NULL,
    PRIMARY KEY (JobName)
);
