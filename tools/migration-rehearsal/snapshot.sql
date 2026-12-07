SELECT 'users' t, COUNT(*) n, SUM(CRC32(CONCAT_WS('|',usr_no,usr_nom,usr_pas,IFNULL(usr_pntg,'~'),IFNULL(usr_lemp,'~')))) c FROM users
UNION ALL SELECT 'lemplacement', COUNT(*), SUM(CRC32(CONCAT_WS('|',lemp_no,lemp_nom))) FROM lemplacement
UNION ALL SELECT 'pointage', COUNT(*), SUM(CRC32(CONCAT_WS('|',pntg_no,pntg_nom))) FROM pointage
UNION ALL SELECT 'products', COUNT(*), SUM(CRC32(CONCAT_WS('|',prd_no,prd_nom,IFNULL(prd_qr,'~')))) FROM products
UNION ALL SELECT 'gestqr', COUNT(*), SUM(CRC32(CONCAT_WS('|',gqr_no,gqr_lemp_no,gqr_usr_no,gqr_prd_no,gqr_date))) FROM gestqr
UNION ALL SELECT 'invontaie', COUNT(*), SUM(CRC32(CONCAT_WS('|',inv_no,inv_lemp_no,inv_pntg_no,inv_usr_no,inv_prd_no,inv_exp,inv_date))) FROM invontaie;
