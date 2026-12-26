-- 0 : domaine compté à part, absent de la liste et des totaux. En attente de décision si ses réglages ont « auto », sinon ignoré.
ALTER TABLE sites ADD COLUMN is_listed INTEGER NOT NULL DEFAULT 1;
UPDATE sites SET is_listed = 0 WHERE settings LIKE '%"auto":true%';

-- Un usage coupé n'est plus mesuré. Un site qui reçoit déjà des appels devient aussi un service : rien ne s'arrête sans qu'on le demande.
UPDATE sites SET settings = REPLACE(settings, '"site":true', '"site":true,"service":true')
WHERE last_call_at IS NOT NULL AND settings LIKE '%"site":true%' AND settings NOT LIKE '%"service":true%';
