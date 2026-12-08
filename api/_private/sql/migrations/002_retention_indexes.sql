CREATE INDEX IX_Sessions_ExpiresAt ON Sessions (expires_at);
CREATE INDEX IX_Captchas_CreatedAt ON Captchas (created_at);
CREATE INDEX IX_FbUsers_Status_CreatedAt ON FbUsers (Status, CreatedAt);
