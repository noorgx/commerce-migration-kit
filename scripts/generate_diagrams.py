"""Writes docs/diagrams/architecture.drawio (9 pages). Run: python scripts/generate_diagrams.py
Export: draw.io -x -f png -p <page, from 1> -o docs/diagrams/<n>.png docs/diagrams/architecture.drawio
"""

import pathlib
from xml.sax.saxutils import escape

OUT = pathlib.Path(__file__).resolve().parent.parent / "docs" / "diagrams" / "architecture.drawio"

# One color meaning on every page
OURS = "#1971C2"  # built in this repo
EXT = "#E8590C"  # outside systems and people's tools
DATA = "#2B8A3E"  # data stores, queues, caches
INFRA = "#495057"  # hosting, CI, network
RED = "#C92A2A"  # failure path
GREY = "#868E96"
FILL = {OURS: "#E7F5FF", EXT: "#FFF4E6", DATA: "#EBFBEE", INFRA: "#F1F3F5", RED: "#FFF5F5"}

# AWS architecture icon colors (official categories)
AWS_COMPUTE = "#ED7100"
AWS_DB = "#C925D1"
AWS_STORAGE = "#7AA116"
AWS_NET = "#8C4FFF"
AWS_SEC = "#DD344C"
AWS_MGMT = "#E7157B"
AWS_APP = "#E7157B"


class Page:
    def __init__(self, key, name, w=1500, h=900):
        self.key, self.name, self.w, self.h = key, name, w, h
        self.cells, self.n = [], 1

    def id(self):
        self.n += 1
        return f"{self.key}{self.n}"

    def add(self, style, value="", x=0, y=0, w=120, h=60, parent="1", edge=False, src=None, tgt=None, points=None):
        cid = self.id()
        a = f'id="{cid}" value="{escape(value, {chr(34): "&quot;"})}" style="{style}" parent="{parent}"'
        if edge:
            a += ' edge="1"' + (f' source="{src}"' if src else "") + (f' target="{tgt}"' if tgt else "")
            pts = ""
            if points:
                pts = '<Array as="points">' + "".join(f'<mxPoint x="{px}" y="{py}"/>' for px, py in points) + "</Array>"
            geo = f'<mxGeometry relative="1" as="geometry">{pts}</mxGeometry>'
        else:
            a += ' vertex="1"'
            geo = f'<mxGeometry x="{x}" y="{y}" width="{w}" height="{h}" as="geometry"/>'
        self.cells.append(f"<mxCell {a}>{geo}</mxCell>")
        return cid

    def title(self, text, sub=""):
        self.add("text;html=1;fontSize=20;fontStyle=1;align=left;verticalAlign=middle;", text, 40, 16, 1000, 32)
        if sub:
            self.add("text;html=1;fontSize=12;fontColor=#495057;align=left;verticalAlign=middle;", sub, 40, 46, 1300, 22)

    def box(self, label, x, y, w, h, color, bold=False, size=12):
        return self.add(
            f"rounded=1;arcSize=8;html=1;whiteSpace=wrap;fillColor={FILL.get(color, '#FFFFFF')};strokeColor={color};"
            f"strokeWidth=1.5;fontSize={size};{'fontStyle=1;' if bold else ''}",
            label, x, y, w, h,
        )

    def db(self, label, x, y, w=120, h=74, color=DATA):
        return self.add(
            f"shape=cylinder3;boundedLbl=1;backgroundOutline=1;size=10;html=1;whiteSpace=wrap;fillColor={FILL[color]};"
            f"strokeColor={color};strokeWidth=1.5;fontSize=11;",
            label, x, y, w, h,
        )

    def queue(self, label, x, y, w=150, h=48):
        return self.add(
            f"shape=mxgraph.basic.layered_rect;dx=8;html=1;whiteSpace=wrap;fillColor={FILL[DATA]};strokeColor={DATA};"
            "strokeWidth=1.5;fontSize=11;",
            label, x, y, w, h,
        )

    def redis(self, label, x, y, size=54):
        # Official Redis logo shape from the draw.io "mscae" / "cisco" set is not stable; use the AWS ElastiCache icon.
        return self.aws("elasticache_for_redis", label, x, y, AWS_DB, size)

    def group(self, label, x, y, w, h, color, dashed=True):
        return self.add(
            f"rounded=1;arcSize=3;html=1;fillColor=none;{'dashed=1;' if dashed else ''}strokeColor={color};strokeWidth=2;"
            f"verticalAlign=top;align=left;spacingLeft=10;spacingTop=4;fontStyle=1;fontColor={color};fontSize=12;",
            label, x, y, w, h,
        )

    def aws_group(self, kind, label, x, y, w, h, stroke, dashed=False):
        icons = {"cloud": "group_aws_cloud_alt", "region": "group_region", "vpc": "group_vpc2",
                 "public": "group_security_group", "private": "group_security_group", "az": None}
        icon = icons.get(kind)
        style = (
            f"points=[];outlineConnect=0;html=1;whiteSpace=wrap;fontSize=12;fontStyle=1;container=1;collapsible=0;"
            f"recursiveResize=0;shape=mxgraph.aws4.group;grIcon=mxgraph.aws4.{icon};strokeColor={stroke};fillColor=none;"
            f"verticalAlign=top;align=left;spacingLeft=30;fontColor={stroke};{'dashed=1;' if dashed else 'dashed=0;'}"
            if icon else
            f"rounded=0;html=1;fillColor=none;dashed=1;strokeColor={stroke};verticalAlign=top;align=center;fontColor={stroke};fontSize=12;fontStyle=1;"
        )
        return self.add(style, label, x, y, w, h)

    def aws(self, res, label, x, y, color, size=54):
        return self.add(
            f"sketch=0;outlineConnect=0;fontColor=#232F3E;gradientColor=none;fillColor={color};strokeColor=#ffffff;dashed=0;"
            f"verticalLabelPosition=bottom;verticalAlign=top;align=center;html=1;fontSize=11;fontStyle=0;aspect=fixed;"
            f"shape=mxgraph.aws4.resourceIcon;resIcon=mxgraph.aws4.{res};labelBackgroundColor=#FFFFFF;",
            label, x, y, size, size,
        )

    def person(self, label, x, y):
        return self.add(
            "shape=umlActor;verticalLabelPosition=bottom;verticalAlign=top;html=1;outlineConnect=0;fontSize=12;"
            "strokeColor=#343A40;fillColor=#FFFFFF;",
            label, x, y, 30, 56,
        )

    def arrow(self, s, t, label="", color=GREY, dashed=False, points=None, both=False):
        return self.add(
            f"edgeStyle=orthogonalEdgeStyle;rounded=1;html=1;endArrow=block;endFill=1;strokeColor={color};strokeWidth=1.5;"
            f"fontSize=10;labelBackgroundColor=#FFFFFF;{'dashed=1;' if dashed else ''}{'startArrow=block;startFill=1;' if both else ''}",
            label, edge=True, src=s, tgt=t, points=points,
        )

    def line(self, s, t, label=""):
        return self.add(f"endArrow=none;html=1;strokeColor={GREY};fontSize=10;labelBackgroundColor=#FFFFFF;", label, edge=True, src=s, tgt=t)

    def text(self, label, x, y, w=300, h=24, size=11, bold=False, color="#212529", align="left"):
        return self.add(
            f"text;html=1;whiteSpace=wrap;align={align};verticalAlign=middle;fontSize={size};fontColor={color};"
            f"{'fontStyle=1;' if bold else ''}",
            label, x, y, w, h,
        )

    def legend(self, x, y):
        self.text("Legend", x, y, 120, 20, 12, True)
        for i, (c, t) in enumerate([(OURS, "Built in this repo"), (EXT, "Outside system / user tool"),
                                    (DATA, "Data store / queue / cache"), (INFRA, "Hosting / CI / network"),
                                    (RED, "Failure path")]):
            self.add(f"rounded=1;html=1;fillColor={FILL[c]};strokeColor={c};strokeWidth=1.5;", "", x, y + 26 + i * 22, 16, 14)
            self.text(t, x + 24, y + 21 + i * 22, 190, 22, 11)

    def table(self, title, fields, x, y, color=DATA, w=240):
        h = 26 + 16 * len(fields)
        cid = self.add(
            f"swimlane;fontStyle=1;startSize=26;fillColor={FILL.get(color, '#fff')};strokeColor={color};html=1;fontSize=12;",
            title, x, y, w, h,
        )
        self.add("text;html=1;align=left;verticalAlign=top;spacingLeft=6;fontSize=10;whiteSpace=wrap;",
                 "<br>".join(fields), 0, 26, w, h - 26, parent=cid)
        return cid

    def az(self, path, label, x, y, size=50):
        return self.add(
            f"image;aspect=fixed;html=1;points=[];align=center;fontSize=11;image=img/lib/azure2/{path}.svg;"
            "verticalLabelPosition=bottom;verticalAlign=top;labelBackgroundColor=#FFFFFF;",
            label, x, y, size, size,
        )

    def phone(self, label, x, y, color=OURS):
        return self.add(
            f"shape=mxgraph.android.phone2;strokeWidth=2;html=1;fillColor={FILL[color]};strokeColor={color};"
            "verticalLabelPosition=bottom;verticalAlign=top;fontSize=11;whiteSpace=wrap;",
            label, x, y, 50, 90,
        )

    def state(self, label, x, y, color=OURS, w=150, h=50):
        return self.add(
            f"rounded=1;arcSize=30;html=1;whiteSpace=wrap;fillColor={FILL[color]};strokeColor={color};fontSize=11;",
            label, x, y, w, h,
        )

    def dot(self, x, y):
        return self.add("ellipse;html=1;fillColor=#212529;strokeColor=none;", "", x, y, 20, 20)

    def xml(self):
        edges = [c for c in self.cells if 'edge="1"' in c]
        others = [c for c in self.cells if 'edge="1"' not in c]
        body = '<mxCell id="0"/><mxCell id="1" parent="0"/>' + "".join(edges + others)
        return (
            f'<diagram id="{self.key}" name="{escape(self.name)}"><mxGraphModel dx="{self.w}" dy="{self.h}" grid="1" gridSize="10" '
            f'guides="1" tooltips="1" connect="1" arrows="1" fold="1" page="1" pageScale="1" pageWidth="{self.w}" '
            f'pageHeight="{self.h}" math="0" shadow="0"><root>{body}</root></mxGraphModel></diagram>'
        )


pages = []


def msg(p, xs, a, b, label, y, color="#212529"):
    p.add(f"endArrow=block;endFill=1;html=1;strokeColor={color};fontSize=10;labelBackgroundColor=#FFFFFF;fontColor={color};", label, edge=True)
    p.cells[-1] = p.cells[-1].replace('<mxGeometry relative="1" as="geometry"></mxGeometry>',
        f'<mxGeometry relative="1" as="geometry"><mxPoint x="{xs[a]}" y="{y}" as="sourcePoint"/><mxPoint x="{xs[b]}" y="{y}" as="targetPoint"/></mxGeometry>')


# ---------- 1. Context ----------
p = Page("ctx", "1 System context", 1400, 760)
p.title("System context (C4 level 1)", "A WooCommerce B2B store, plus a tool that moves a Magento store to Shopify or BigCommerce")
buyer = p.person("B2B buyer", 70, 140)
manager = p.person("Store manager", 70, 330)
eng = p.person("Migration engineer", 70, 540)
woo = p.box("<b>WooCommerce store</b><br>B2B tier prices, subscriptions<br>(plugin in this repo)", 300, 110, 270, 100, OURS)
mig = p.box("<b>Migration tool</b><br>PHP CLI: migrate, reconcile,<br>retry failed", 300, 500, 270, 100, OURS)
mag = p.box("<b>Magento 2 / Mage-OS</b><br>source store, REST V1", 700, 380, 260, 70, EXT)
shop = p.box("<b>Shopify</b><br>Admin GraphQL 2026-07", 700, 520, 260, 60, EXT)
bc = p.box("<b>BigCommerce</b><br>REST v2 + v3", 700, 620, 260, 60, EXT)
pay = p.box("<b>Payment / email</b><br>invoice email for renewals", 700, 140, 260, 60, EXT)
gh = p.box("<b>GitHub Actions</b><br>unit, integration, contract, e2e", 1050, 330, 260, 70, INFRA)
p.arrow(buyer, woo, "orders, volume prices")
p.arrow(manager, woo, "tiers, subscriptions")
p.arrow(eng, mig, "runs, reviews report")
p.arrow(woo, pay, "renewal invoice")
p.arrow(mig, mag, "reads (REST)")
p.arrow(mig, shop, "upserts (GraphQL)")
p.arrow(mig, bc, "upserts (REST)")
p.arrow(gh, mig, "tests", dashed=True)
p.legend(1150, 540)
pages.append(p)

# ---------- 2. Containers ----------
p = Page("cnt", "2 Containers", 1600, 860)
p.title("Containers (C4 level 2)", "docker compose profiles: woo, magento, targets, tools")
p.group("profile woo", 40, 90, 480, 400, OURS)
wp = p.box("<b>wordpress</b> :8080<br>WordPress 7.2, PHP 8.4, Apache<br>WooCommerce 11.3.2 + plugin", 70, 130, 420, 80, OURS)
wdb = p.db("wp-db<br>MariaDB 11.4", 90, 280, 140, 90)
wr = p.redis("wp-redis<br>Redis 8.6 object cache", 330, 290)
p.arrow(wp, wdb, "SQL")
p.arrow(wp, wr, "RESP :6379")
p.group("profile magento", 560, 90, 480, 400, EXT)
mg = p.box("<b>magento</b> :8082<br>Mage-OS 4.1.0 + Luma sample data<br>REST V1", 590, 130, 420, 80, EXT)
mdb = p.db("mage-db<br>MariaDB 11.4", 610, 280, 140, 90)
os_ = p.box("<b>opensearch</b> 2.19<br>catalog search", 820, 290, 170, 60, EXT)
p.arrow(mg, mdb, "SQL")
p.arrow(mg, os_, "HTTP :9200")
p.group("profile tools + targets", 40, 530, 1520, 290, INFRA)
cli = p.box("<b>migrator</b> (PHP 8.4 CLI)<br>Symfony Console, Guzzle", 70, 580, 300, 70, OURS)
st = p.db("var/state.sqlite<br>id map, hashes,<br>failures, runs", 110, 690, 170, 110)
smock = p.box("<b>shopify-mock</b> :8090<br>official 2026-07 schema,<br>cost throttle, SQLite", 700, 580, 300, 80, INFRA)
bmock = p.box("<b>bigcommerce-mock</b> :8091<br>catalog/customers/orders/redirects,<br>rate-limit headers, SQLite", 1080, 580, 330, 80, INFRA)
contracts = p.box("<b>contracts/</b><br>Shopify introspection, 6 BigCommerce OpenAPI files", 700, 720, 710, 50, DATA)
p.arrow(cli, st, "PDO")
p.arrow(cli, mg, "1 GET /rest/V1/*", points=[(400, 615), (400, 520), (800, 520)])
p.arrow(cli, smock, "2 POST graphql.json")
p.arrow(cli, bmock, "3 REST JSON", points=[(400, 640), (400, 680), (1245, 680)])
p.legend(1250, 220)
pages.append(p)

# ---------- 3. Cloud deployment ----------
p = Page("dep", "3 Cloud deployment", 1600, 900)
p.title("Cloud deployment: WooCommerce on AWS (Terraform)", "deploy/terraform: validated in CI, not applied (it bills). Shopify/BigCommerce are SaaS.")
p.aws_group("cloud", "AWS eu-central-1", 40, 90, 1240, 770, "#232F3E")
p.aws_group("vpc", "VPC 10.40.0.0/16 (2 AZs)", 70, 130, 1180, 700, "#8C4FFF")
p.aws_group("public", "public subnets", 100, 170, 1120, 150, "#7AA116", dashed=True)
alb = p.aws("application_load_balancer", "ALB :443 (TLS 1.3)<br>:80 -> 301 https", 300, 210, AWS_NET)
nat = p.aws("nat_gateway", "NAT gateway", 760, 210, AWS_NET)
igw = p.aws("internet_gateway", "Internet gateway", 1050, 210, AWS_NET)
p.aws_group("private", "private subnets", 100, 360, 1120, 450, "#147EBA", dashed=True)
asg = p.aws("auto_scaling2", "Auto Scaling 1-3<br>target CPU 60%", 160, 430, AWS_COMPUTE)
ec2 = p.aws("ec2", "EC2 t4g.small (Graviton)<br>WordPress image, IMDSv2", 380, 430, AWS_COMPUTE)
rds = p.aws("rds_mariadb_instance", "RDS MariaDB 11.4<br>encrypted, 7-day backups", 640, 430, AWS_DB)
cache = p.aws("elasticache_for_redis", "ElastiCache Valkey 8<br>object cache", 860, 430, AWS_DB)
efs = p.aws("elastic_file_system", "EFS: uploads<br>shared by instances", 1060, 430, AWS_STORAGE)
ssm = p.aws("systems_manager", "SSM: db password,<br>Session Manager (no SSH)", 380, 640, AWS_MGMT)
acm = p.aws("certificate_manager", "ACM certificate", 160, 640, AWS_SEC)
user = p.person("Browser", 1350, 220)
p.arrow(user, alb, "1 HTTPS", points=[(1365, 160), (327, 160)])
p.arrow(alb, ec2, "2 HTTP :80 (web SG)")
p.arrow(asg, ec2, "")
p.arrow(ec2, rds, "3 :3306")
p.arrow(ec2, cache, "4 :6379", points=[(407, 560), (887, 560)])
p.arrow(ec2, efs, "5 NFS :2049", points=[(407, 590), (1087, 590)])
p.arrow(ec2, ssm, "", dashed=True)
p.arrow(acm, alb, "", dashed=True, points=[(110, 667), (110, 237)])
p.arrow(ec2, nat, "egress (updates, payment APIs)", dashed=True, points=[(470, 457), (787, 340)])
p.text("Security groups: internet -> ALB only; ALB -> web :80; web -> data (3306, 6379, 2049). Nothing else.", 100, 780, 1100, 24, 11)
p.legend(1330, 620)
pages.append(p)

# ---------- 4. Data flow ----------
p = Page("df", "4 Data flow", 1600, 780)
p.title("Data flow: one migration run", "Source records -> canonical model -> target upserts, with state, retries and a reconciliation report")
src = p.box("<b>Magento REST</b><br>products + configurable children,<br>categories, customers, orders", 40, 140, 260, 90, EXT)
mp = p.box("<b>canonical model</b><br>Product, Variant, Customer,<br>Order, Redirect", 360, 140, 240, 90, OURS)
hs = p.box("<b>content hash</b><br>unchanged -> skip", 660, 140, 200, 60, OURS)
st = p.db("state.sqlite<br>id map + hash", 690, 270, 150, 90)
wr = p.box("<b>writer</b> (Shopify or BigCommerce)<br>natural-key upsert", 920, 140, 280, 70, OURS)
rt = p.box("<b>retry policy</b><br>429/5xx: backoff + jitter,<br>reset headers, cost bucket", 920, 260, 280, 80, OURS)
tg = p.box("<b>target store</b>", 1280, 145, 200, 60, EXT)
dl = p.db("failures<br>(dead letters)", 1000, 400, 150, 90, RED)
rc = p.box("<b>reconcile</b><br>counts, titles + every variant price,<br>every order total to the cent", 360, 430, 320, 80, OURS)
rep = p.box("var/reconcile-&lt;target&gt;.md / .json", 760, 450, 200, 50, DATA)
for a, b, l in [(src, mp, "1 read"), (mp, hs, "2"), (hs, wr, "3 changed"), (wr, tg, "4 upsert")]:
    p.arrow(a, b, l)
p.arrow(hs, st, "lookup", dashed=True)
p.arrow(wr, st, "5 record id + hash", points=[(1060, 315), (840, 315)])
p.arrow(wr, rt, "")
p.arrow(rt, dl, "refused / gave up", color=RED)
p.arrow(st, rc, "6", points=[(765, 400), (520, 400)])
p.arrow(rc, rep, "")
p.arrow(dl, mp, "--only-failed", dashed=True, points=[(1075, 560), (480, 560), (480, 230)])
p.legend(1300, 520)
pages.append(p)

# ---------- 5. Sequence ----------
p = Page("seq", "5 Sequence", 1600, 900)
p.title("Sequence: migrate one order to BigCommerce", "Happy path in black, failure paths in red")
cols = [("Migrator", OURS), ("State (SQLite)", DATA), ("Magento", EXT), ("BigCommerce", EXT)]
xs = []
for i, (n, c) in enumerate(cols):
    x = 100 + i * 340
    xs.append(x + 90)
    p.box(f"<b>{n}</b>", x, 90, 180, 40, c)
    p.add(f"line;strokeWidth=1;direction=south;html=1;dashed=1;strokeColor={GREY};", "", x + 89, 130, 2, 740)
msg(p, xs, 0, 2, "GET /V1/orders?searchCriteria (page of 100)", 170)
msg(p, xs, 0, 1, "unchanged(order, hash)? -> no", 210)
msg(p, xs, 0, 1, "customer + variant target ids", 245)
msg(p, xs, 0, 3, "GET /v2/orders?min/max_date_created (natural key: staff note)", 285)
msg(p, xs, 3, 0, "204 none", 320)
msg(p, xs, 0, 3, "POST /v2/orders (totals as overrides, status 10)", 360)
msg(p, xs, 3, 0, "201 {id}", 395)
msg(p, xs, 0, 1, "record(order -> id, hash)", 435)
p.add(f"rounded=1;arcSize=4;html=1;whiteSpace=wrap;fillColor=none;strokeColor={RED};strokeWidth=1.5;fontSize=12;align=left;verticalAlign=top;spacingLeft=12;spacingTop=6;",
      "<b>alt: failures</b>", 60, 480, 1440, 360)
msg(p, xs, 3, 0, "429 + X-Rate-Limit-Time-Reset-Ms: 22000", 530, RED)
p.text("wait exactly the reset time, repeat the GET (POST only repeated on 429/503: not processed)", 120, 545, 1000, 22, 10, color=RED)
msg(p, xs, 3, 0, "timeout on POST", 610, RED)
p.text("never repeated blindly: next run finds the order by its staff note, so no duplicate", 120, 625, 1000, 22, 10, color=RED)
msg(p, xs, 3, 0, "422 validation error", 690, RED)
msg(p, xs, 0, 1, "fail(order, error): run continues; migrate --only-failed later", 725, RED)
p.text("Run killed mid-way: rerun skips everything recorded; target upserts make even a lost state safe.", 120, 780, 1200, 22, 11, color=RED)
pages.append(p)

# ---------- 6. Use cases ----------
p = Page("uc", "6 Use cases", 1400, 780)
p.title("Use cases")
buyer = p.person("B2B buyer", 80, 150)
mgr = p.person("Store manager", 80, 400)
eng = p.person("Migration engineer", 1260, 300)
p.group("WooCommerce store", 240, 90, 420, 640, OURS)
p.group("Migration tool", 720, 90, 460, 640, OURS)
w = [("See volume prices", 260, 120), ("Order at tier price", 260, 200), ("Subscribe to a product", 260, 280),
     ("Pause / resume / cancel (REST)", 260, 360), ("Pay a renewal invoice", 260, 440), ("Set tiers per product", 260, 540), ("Mark a customer as B2B", 260, 620)]
m = [("Pilot run (--limit)", 740, 140), ("Dry run (--dry-run)", 740, 220), ("Full or delta migration", 740, 300), ("Retry failures (--only-failed)", 740, 380),
     ("Reconcile and read report", 740, 460), ("Re-apply after a fix (--force)", 740, 540), ("Check status", 740, 620)]
wi = [p.add(f"ellipse;html=1;whiteSpace=wrap;fillColor={FILL[OURS]};strokeColor={OURS};fontSize=11;", t, x, y, 380, 56) for t, x, y in w]
mi = [p.add(f"ellipse;html=1;whiteSpace=wrap;fillColor={FILL[OURS]};strokeColor={OURS};fontSize=11;", t, x, y, 420, 56) for t, x, y in m]
for i in range(5):
    p.line(buyer, wi[i])
for i in (5, 6):
    p.line(mgr, wi[i])
for i in range(7):
    p.line(eng, mi[i])
pages.append(p)

# ---------- 7. Modules ----------
p = Page("mod", "7 Modules", 1600, 820)
p.title("Modules and classes", "Left: WooCommerce plugin (domain core, thin hooks). Right: migrator (source, model, targets).")
def cls(name, fields, x, y, color=OURS, w=240):
    return p.table(name, fields, x, y, color, w)
p.group("b2b-subscriptions plugin", 30, 90, 720, 700, OURS)
tp = cls("Domain\\TierPricing", ["unitPrice(base, qty, isB2B)", "lineTotal(), unitsToNextTier()"], 60, 130)
iv = cls("Domain\\Interval (enum)", ["next(from, anchorDay)"], 330, 130)
sb = cls("Domain\\Subscription", ["start(), transition()", "isDue(), advance(), renewalKey()"], 60, 260)
ss = cls("Domain\\SubscriptionStatus", ["active, paused, past_due, cancelled", "canBecome()"], 330, 260)
repo = cls("SubscriptionRepository", ["insertOnce() (unique order item)", "due(), claimRenewal() (unique key)"], 60, 420, DATA)
pr = cls("Integration\\Pricing", ["woocommerce_before_calculate_totals"], 330, 420)
rn = cls("Integration\\Renewals", ["Action Scheduler, hourly", "run(): create, claim, advance"], 60, 560)
rc = cls("Integration\\RestController", ["b2bs/v1/subscriptions", "pause | resume | cancel"], 330, 560)
for a, b in [(sb, iv), (sb, ss), (rn, repo), (rn, tp), (pr, tp), (rc, repo)]:
    p.arrow(a, b, "")
p.group("migrator", 790, 90, 780, 700, OURS)
ms = cls("Source\\MagentoSource", ["products(), customers()", "orders(), redirects()"], 820, 130, EXT)
mo = cls("Model\\*", ["Product, Variant, Customer", "Order, OrderLine, Redirect"], 1100, 130)
ti = cls("Target (interface)", ["upsertProduct/Customer", "createOrder, upsertRedirect", "counts, fetchProduct"], 1100, 290)
sh = cls("ShopifyTarget", ["productSet(identifier: handle)", "ShopifyThrottle (cost bucket)"], 950, 470)
bc = cls("BigCommerceTarget", ["upsert by SKU / email", "PUT redirects, total overrides"], 1230, 470)
mg = cls("Migrator", ["run(entities, dryRun, limit,", "onlyFailed, force)"], 820, 290)
st = cls("StateStore (SQLite)", ["id_map, sku_map, failures, runs"], 820, 620, DATA)
rco = cls("Reconciler", ["counts, prices, order totals"], 1100, 620)
hc = cls("Http\\HttpClient + RetryPolicy", ["429/5xx, reset headers, jitter"], 1330, 620, INFRA, 220)
inh = f"endArrow=block;endFill=0;html=1;strokeColor={GREY};"
p.add(inh, "", edge=True, src=sh, tgt=ti)
p.add(inh, "", edge=True, src=bc, tgt=ti)
for a, b in [(mg, ms), (mg, ti), (mg, st), (ms, mo), (rco, st)]:
    p.arrow(a, b, "")
pages.append(p)

# ---------- 8. ERD ----------
p = Page("erd", "8 ERD", 1500, 760)
p.title("Tables", "Plugin tables in WordPress (left) and the migrator's SQLite state (right)")
subs = p.table("wp_b2bs_subscriptions", ["<b>id</b>", "user_id, product_id, quantity", "billing_interval, anchor_day", "next_renewal, status", "parent_order_id", "<b>order_item_id (unique)</b>"], 40, 110, OURS, 280)
ren = p.table("wp_b2bs_renewals", ["<b>id</b>", "<i>subscription_id</i>", "<b>renewal_key (unique)</b>", "order_id, created_at"], 40, 380, OURS, 280)
wco = p.table("WooCommerce orders (HPOS)", ["<b>id</b>, status, total", "meta _b2bs_renewal_of"], 400, 380, EXT, 260)
pm = p.table("wp_postmeta (products)", ["_b2bs_tiers (JSON)", "_b2bs_interval"], 400, 110, EXT, 260)
im = p.table("id_map", ["<b>target, entity, source_id</b>", "target_id, hash, migrated_at"], 800, 110, DATA, 300)
sk = p.table("sku_map", ["<b>target, sku</b>", "target_id"], 800, 300, DATA, 300)
fl = p.table("failures", ["<b>target, entity, source_id</b>", "error, attempts, last_at"], 1150, 110, RED, 300)
rn = p.table("runs", ["<b>id</b>, target", "started_at, finished_at, stats"], 1150, 300, DATA, 300)
rel = f"edgeStyle=entityRelationEdgeStyle;html=1;endArrow=ERmandOne;startArrow=ERzeroToMany;strokeColor={GREY};"
p.add(rel, edge=True, src=ren, tgt=subs)
p.add(rel, edge=True, src=ren, tgt=wco)
p.legend(1150, 520)
pages.append(p)

# ---------- 9. States ----------
p = Page("st", "9 State machines", 1500, 780)
p.title("State machines", "Top: a subscription. Bottom: one record in a migration run")
s0 = p.dot(40, 195)
act = p.state("active", 100, 180, DATA)
pau = p.state("paused", 380, 80)
pdue = p.state("past_due<br>(renewal unpaid 7 days)", 380, 280, EXT, 180, 60)
can = p.state("cancelled<br>(final)", 700, 180, RED)
p.arrow(s0, act, "order paid")
p.arrow(act, pau, "pause", points=[(175, 105)])
p.arrow(pau, act, "resume", dashed=True, points=[(330, 130), (230, 130)])
p.arrow(act, pdue, "grace over", points=[(175, 310)])
p.arrow(pdue, act, "renewal paid", dashed=True, points=[(330, 260), (230, 260)])
p.arrow(act, can, "cancel")
p.arrow(pau, can, "cancel", points=[(775, 105)])
p.arrow(pdue, can, "cancel", points=[(775, 310)])
p.text("Renewal (hourly): active and due -> pending order (claimed by renewal key) -> next date", 100, 360, 900, 22, 11)
r0 = p.dot(40, 545)
src = p.state("read from source", 100, 530)
unch = p.state("unchanged<br>(hash match): skip", 380, 430, DATA)
wri = p.state("writing", 380, 600)
done = p.state("recorded<br>(id + hash)", 660, 530, DATA)
ret = p.state("retrying<br>(429/5xx)", 660, 680, EXT)
fail = p.state("failed<br>(dead letter)", 940, 600, RED)
p.arrow(r0, src)
p.arrow(src, unch, "same hash", points=[(175, 455)])
p.arrow(src, wri, "new / changed / --force", points=[(175, 625)])
p.arrow(wri, done, "2xx", points=[(455, 555)])
p.arrow(wri, ret, "429/5xx", points=[(455, 705)])
p.arrow(ret, wri, "after wait", dashed=True, points=[(560, 705), (560, 650)])
p.arrow(wri, fail, "4xx / gave up", color=RED)
p.arrow(fail, wri, "--only-failed", dashed=True, points=[(1015, 760), (520, 760), (520, 650)])
p.legend(1200, 440)
pages.append(p)

OUT.parent.mkdir(parents=True, exist_ok=True)
OUT.write_text('<mxfile host="generate_diagrams.py">' + "".join(pg.xml() for pg in pages) + "</mxfile>\n", encoding="utf-8")
print(f"wrote {OUT} ({len(pages)} pages)")
