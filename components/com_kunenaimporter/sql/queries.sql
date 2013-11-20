-- Find conflicting users (same username and email, but registered twice)
SELECT a.id, a.extid, b.extid, a.username, b.username
FROM `j25_kunenaimporter_users` AS a
INNER JOIN `j25_kunenaimporter_users` AS b ON a.id = b.id
WHERE a.extid < b.extid

-- Add missing poll ids to the topics.
UPDATE #__kunena_topics AS t INNER JOIN #__kunena_polls AS p ON t.id=p.threadid
SET t.poll_id=p.id
