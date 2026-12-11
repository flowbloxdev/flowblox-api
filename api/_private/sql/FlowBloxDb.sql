CREATE TABLE `FbUsers` (
    `UserID` INT NOT NULL AUTO_INCREMENT,
    `FirstName` VARCHAR(100) NULL,
    `LastName` VARCHAR(100) NULL,
    `UserName` VARCHAR(100) NOT NULL UNIQUE,
    `EMail` VARCHAR(255) NOT NULL UNIQUE,
    `Password` VARCHAR(255) NOT NULL,
    `RegistrationCode` VARCHAR(255) NULL,
	`PasswordResetCode` VARCHAR(255) NULL,
    `PasswordResetExpiresAt` DATETIME NULL,
    `PasswordResetAttempts` INT NOT NULL DEFAULT 0,
    `DoubleOptInGUID` VARCHAR(255) NULL,
    `Status` ENUM('Created', 'Confirmed') NOT NULL DEFAULT 'Created',
    `CreatedAt` DATETIME NOT NULL,
    `UpdatedAt` DATETIME NOT NULL,
    PRIMARY KEY (`UserID`)
);

CREATE TABLE `Extension` (
    `ExtensionID` INT NOT NULL AUTO_INCREMENT,
    `Guid` VARCHAR(32) NOT NULL, -- Neue Spalte für GUID hinzugefügt
    `Name` VARCHAR(255) NOT NULL,
    `Description` TEXT NOT NULL,
    `CreatedBy` INT NOT NULL,
    `CreatedAt` DATETIME NOT NULL,
    `UpdatedAt` DATETIME NOT NULL,
	`Active` BOOLEAN DEFAULT TRUE,
    `DownloadCount` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`ExtensionID`),
    FOREIGN KEY (`CreatedBy`) REFERENCES FbUsers(`UserID`)
);

CREATE TABLE `ExtensionVersion` (
    `VersionID` INT NOT NULL AUTO_INCREMENT,
    `ExtensionID` INT NOT NULL,
    `Version` VARCHAR(50) NOT NULL,
	`RuntimeVersion` VARCHAR(50) NOT NULL,
    `Changes` TEXT NOT NULL,
    `Content` LONGBLOB NULL,
    `CreatedAt` DATETIME NOT NULL,
	`Released` BOOLEAN DEFAULT FALSE,
	`ReleaseDate` DATETIME NULL,
	`Active` BOOLEAN DEFAULT TRUE,
	`IsBackwardCompatible`  BOOLEAN DEFAULT TRUE,
	`UploadDate` DATETIME NULL,
    `DownloadCount` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`VersionID`),
    FOREIGN KEY (`ExtensionID`) REFERENCES `Extension`(`ExtensionID`)
);

CREATE TABLE ExtensionVersionDependency (
    DependencyID INT NOT NULL AUTO_INCREMENT,
	ExtensionVersionID INT NOT NULL, 
    DependentExtensionID INT NOT NULL, 
    DependentVersion VARCHAR(50) NOT NULL, 
    CreatedAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UpdatedAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (DependencyID),
    FOREIGN KEY (ExtensionVersionID) REFERENCES ExtensionVersion(VersionID),
    FOREIGN KEY (DependentExtensionID) REFERENCES Extension(ExtensionID),
    UNIQUE (ExtensionVersionID, DependentExtensionID, DependentVersion) -- Stellt sicher, dass es keine doppelten Einträge für dieselbe Abhängigkeit gibt
);

CREATE TABLE `FbProject` (
    `Classification` VARCHAR(16) NOT NULL DEFAULT 'Solution',
    `ProjectID` INT NOT NULL AUTO_INCREMENT,
    `Guid` VARCHAR(32) NOT NULL,
    `Name` VARCHAR(255) NOT NULL,
    `Description` TEXT NOT NULL,
    `Visibility` TINYINT NOT NULL DEFAULT 0, -- 0=Private, 1=Public, 2=Dedicated
    `Content` LONGBLOB NULL,               	 -- serialized *.fbprj
    `CreatedBy` INT NOT NULL,
    `CreatedAt` DATETIME NOT NULL,
    `UpdatedAt` DATETIME(6) NOT NULL,
    `Revision` BIGINT NOT NULL DEFAULT 1,
    `DownloadCount` BIGINT UNSIGNED NOT NULL DEFAULT 0,
	PRIMARY KEY (`ProjectID`),
	UNIQUE KEY `UX_FbProject_Guid` (`Guid`),
	KEY `IX_FbProject_Name` (`Name`),
	KEY `IX_FbProject_CreatedBy` (`CreatedBy`),
	KEY `IX_FbProject_Visibility` (`Visibility`),
	KEY `IX_FbProject_UpdatedAt` (`UpdatedAt`),
	CONSTRAINT `FK_FbProject_CreatedBy` FOREIGN KEY (`CreatedBy`) REFERENCES `FbUsers`(`UserID`)
);

CREATE TABLE IF NOT EXISTS `FbProjectVersion` (
    `ProjectVersionID` INT NOT NULL AUTO_INCREMENT,
    `ProjectID` INT NOT NULL,
    `VersionNumber` INT NOT NULL,
    `Comment` TEXT NULL,
    `Content` LONGBLOB NOT NULL,
    `CreatedBy` INT NOT NULL,
    `CreatedAt` DATETIME NOT NULL,

    `DownloadCount` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`ProjectVersionID`),

    UNIQUE KEY `UX_FbProjectVersion_ProjectID_VersionNumber` (`ProjectID`, `VersionNumber`),
    KEY `IX_FbProjectVersion_ProjectID` (`ProjectID`),
    KEY `IX_FbProjectVersion_CreatedAt` (`CreatedAt`),

    CONSTRAINT `FK_FbProjectVersion_ProjectID` FOREIGN KEY (`ProjectID`) REFERENCES `FbProject`(`ProjectID`) ON DELETE CASCADE,
    CONSTRAINT `FK_FbProjectVersion_CreatedBy` FOREIGN KEY (`CreatedBy`) REFERENCES `FbUsers`(`UserID`)
);

CREATE TABLE `Sessions` (
    `session_id` VARCHAR(128) NOT NULL,
    `user_id` INT NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `expires_at` TIMESTAMP NULL,
    PRIMARY KEY (`session_id`),
    FOREIGN KEY (`user_id`) REFERENCES FbUsers(`UserID`)
);

CREATE TABLE `Captchas` (
    `captcha_id` VARCHAR(36) NOT NULL,
    `captcha_code` VARCHAR(6) NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`captcha_id`)
);

CREATE INDEX idx_guid ON Extension(Guid);

CREATE TABLE IF NOT EXISTS FbMaintenanceState (
    JobName VARCHAR(64) NOT NULL,
    LastAttemptAt DATETIME NOT NULL,
    LastSuccessAt DATETIME NULL,
    PRIMARY KEY (JobName)
);
