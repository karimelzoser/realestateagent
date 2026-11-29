-- ASK demo leads (OPTIONAL). Every name, phone and email here is invented.
-- Import in phpMyAdmin only if you want the pipeline board and dashboard to look busy.
-- No conversations are created, so the follow-up cron has nothing to send and no
-- WhatsApp message can leave the server for these rows.
--
-- Run this AFTER the CSVs are imported, on the same database as the app.

SET @bid := (SELECT id FROM brokerages ORDER BY id LIMIT 1);

INSERT INTO leads (brokerage_id, phone, name, email, budget_min, budget_max, payment_mode, down_payment,
                   areas, unit_type, purpose, timeline, notes, source, score, stage_key, status, consent_at, consent_source)
VALUES
(@bid,'+201000000101','Mariam Adel','mariam.demo@example.com',9000000,12000000,'installments',1500000,
 'New Cairo - Fifth Settlement','apartment','live','6 months','Two bedrooms for her and her husband; wants a garden view.','WhatsApp ad',82,'qualified','new',NOW(),'demo import'),
(@bid,'+201000000102','Omar Sabry','omar.demo@example.com',14000000,18000000,'installments',2500000,
 'Sheikh Zayed','apartment','live','3 months','Family of four moving from Mohandessin; schools matter.','Instagram',74,'contacted','new',NOW(),'demo import'),
(@bid,'+201000000103','Nour Hassan','nour.demo@example.com',20000000,26000000,'installments',4000000,
 'Sheikh Zayed','duplex','live','9 months','Wants a duplex with a private garden; flexible on delivery.','Referral',68,'new','new',NOW(),'demo import'),
(@bid,'+201000000104','Ahmed Fathy','ahmed.demo@example.com',6000000,8000000,'installments',900000,
 'New Cairo - Beit Al Watan','apartment','invest','3 months','Investor; wants the lowest price per meter and a long plan.','Website form',61,'new','new',NOW(),'demo import'),
(@bid,'+201000000105','Salma Youssef','salma.demo@example.com',11000000,14000000,'cash',0,
 'New Cairo - Fifth Settlement','apartment','live','1 month','Cash buyer; asked about the discount for full payment.','WhatsApp ad',88,'viewing','new',NOW(),'demo import'),
(@bid,'+201000000106','Khaled Mansour','khaled.demo@example.com',30000000,40000000,'installments',6000000,
 'New Zayed','villa','live','12 months','Looking for a standalone villa with a garage for two cars.','Referral',79,'viewing','new',NOW(),'demo import'),
(@bid,'+201000000107','Yasmin Kamel','yasmin.demo@example.com',7000000,9500000,'installments',1000000,
 'New Zayed','townhouse','live','6 months','First home; needs a plan under nine years.','Facebook',57,'contacted','new',NOW(),'demo import'),
(@bid,'+201000000108','Tarek El Sayed','tarek.demo@example.com',5000000,7500000,'installments',800000,
 'New Cairo - North Teseen','office','invest','2 months','Small clinic for a physiotherapy practice; needs parking.','Instagram',65,'qualified','new',NOW(),'demo import'),
(@bid,'+201000000109','Hana Mostafa','hana.demo@example.com',13000000,17000000,'installments',2200000,
 'Sheikh Zayed','penthouse','live','8 months','Penthouse with a roof terrace; ready or near-ready preferred.','WhatsApp ad',71,'negotiation','new',NOW(),'demo import'),
(@bid,'+201000000110','Mostafa Gamal','mostafa.demo@example.com',8500000,11000000,'installments',1200000,
 'New Cairo - Fifth Settlement','apartment','live','4 months','Asked for a school district and a quiet building.','Referral',63,'contacted','new',NOW(),'demo import'),
(@bid,'+201000000111','Dina Raafat','dina.demo@example.com',16000000,21000000,'cash',0,
 'Sheikh Zayed','apartment','live','2 months','Cash; comparing Zahra Park with a ready alternative.','Website form',84,'negotiation','new',NOW(),'demo import'),
(@bid,'+201000000112','Youssef Amin','youssef.demo@example.com',4000000,5500000,'installments',600000,
 'New Cairo - Fifth Settlement','studio','invest','5 months','Small ticket investor; wants a studio to rent out.','Instagram',49,'new','new',NOW(),'demo import'),
(@bid,'+201000000113','Farida Shawky','farida.demo@example.com',22000000,28000000,'installments',4500000,
 'New Zayed','twinhouse','live','10 months','Twin house for a family of five; delivery in 2029 is fine.','Referral',76,'qualified','new',NOW(),'demo import'),
(@bid,'+201000000114','Hassan Adel','hassan.demo@example.com',9500000,12500000,'installments',1400000,
 'New Cairo - Beit Al Watan','duplex','live','7 months','Wants semi-finished to finish himself.','Facebook',58,'won','new',NOW(),'demo import');
