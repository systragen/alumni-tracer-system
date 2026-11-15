-- Optional: the script and the Reports page create these tables by themselves.
-- Run this in phpMyAdmin (database alumni_tracer > SQL tab) only if you prefer to create them by hand.
CREATE TABLE IF NOT EXISTS survey_remark_analysis (
  survey_id   INT PRIMARY KEY,
  status      VARCHAR(10) NOT NULL,          -- ok / failed
  analyzed_at DATETIME NOT NULL
);
CREATE TABLE IF NOT EXISTS survey_remark_themes (
  survey_id INT NOT NULL,
  theme     VARCHAR(30) NOT NULL,
  PRIMARY KEY (survey_id, theme)
);
