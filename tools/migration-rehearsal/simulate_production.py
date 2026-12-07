# Generates a production-LIKE dataset (fake data) for rehearsing the migrations
# when the real backup is not available. Usage: python3 simulate_production.py 1|0
# (1 = invontaie already has inv_qte, 0 = original hand-made table without it).
# Load it AFTER running the migrations of origin/main on an empty database.
import random, sys
random.seed(42)
with_qte = sys.argv[1] == "1"
out = []
w = out.append
w("SET FOREIGN_KEY_CHECKS=1;")
w("""CREATE TABLE `pointage` (`pntg_no` bigint NOT NULL AUTO_INCREMENT, `pntg_nom` varchar(255) NOT NULL, PRIMARY KEY (`pntg_no`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;""")
qte = "`inv_qte` double DEFAULT NULL," if with_qte else ""
w(f"""CREATE TABLE `invontaie` (
  `inv_no` bigint NOT NULL AUTO_INCREMENT, `inv_lemp_no` bigint NOT NULL, `inv_pntg_no` bigint NOT NULL,
  `inv_usr_no` bigint NOT NULL, `inv_prd_no` varchar(255) NOT NULL, `inv_exp` varchar(255) NOT NULL, {qte}
  `inv_date` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (`inv_no`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;""")
hashpw = "$2y$10$abcdefghijklmnopqrstuuJ1Q3b8nqXx0mY0pKfT6lO4m2C7gG8yW"
for i,n in enumerate(["Ali Ouali","Karima Benali","Admin Zakawatt","Ancien employé"],1):
    w(f"INSERT INTO users (usr_no,usr_nom,usr_pas,usr_pntg,usr_lemp,created_at,updated_at) VALUES ({i},'{n.replace(chr(39),chr(39)*2)}','{hashpw}',{1 if i<4 else 'NULL'},{(i%4)+1 if i<4 else 'NULL'},NOW(),NOW());")
for i in range(1,5): w(f"INSERT INTO lemplacement (lemp_no,lemp_nom) VALUES ({i},'Dépôt {i} – Zone é');")
w("INSERT INTO pointage (pntg_no,pntg_nom) VALUES (1,'Inventaire 2025'),(2,'Recomptage décembre');")
prds=[]
for i in range(1,401):
    p = f"PRD{i:05d}" if i%7 else f"ART-{i}/é"
    prds.append(p)
    qr = f"'QR-{p}-{'x'*random.randint(0,200)}'" if i%3==0 else "NULL"
    w(f"INSERT INTO products (prd_no,prd_nom,prd_qr,prd_qte) VALUES ('{p}','Produit {i} « spécial »',{qr},{random.randint(0,500)});")
gq={}
for i in range(300):
    u=random.choice([1,2]); l=(u%4)+1; p=random.choice(prds)
    if (l,u,p) in [(k[0],k[1],v) for k,v in gq.items()]: continue
    n=sum(1 for k in gq if k[0]==l and k[1]==u)+1
    gq[(l,u,n)]=p
    w(f"INSERT INTO gestqr (gqr_no,gqr_lemp_no,gqr_usr_no,gqr_prd_no,gqr_date) VALUES ({n},{l},{u},'{p}','2025-12-0{random.randint(1,9)} 10:00:00');")
exps=["3","2*6","10+5","1.5","0","12*3+4","7"]
for i in range(1,6001):
    u=random.choice([1,2,1,2,3,4]); l=random.randint(1,4); pn=random.choice([1,1,2]); p=random.choice(prds); e=random.choice(exps)
    q = f"{eval(e)}," if with_qte else ""
    if with_qte and i%50==0: q="NULL,"
    cols = "inv_lemp_no,inv_pntg_no,inv_usr_no,inv_prd_no,inv_exp,"+("inv_qte," if with_qte else "")+"inv_date"
    w(f"INSERT INTO invontaie ({cols}) VALUES ({l},{pn},{u},'{p}','{e}',{q}'2025-12-{random.randint(1,28):02d} {random.randint(7,18):02d}:00:00');")
# gaps in inv_no (deleted rows in prod)
w("DELETE FROM invontaie WHERE inv_no % 97 = 0;")
print("\n".join(out))
