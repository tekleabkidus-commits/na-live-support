# 40 replies of one person in ONE chat, one per second; only the WORKER loses its database (its own network), the app and the lanes keep it
import sys
from dbaway import *
how,secs,chat,n,gap,cuts=sys.argv[1],float(sys.argv[2]),sys.argv[3],int(sys.argv[4]),int(sys.argv[5]),int(sys.argv[6]) if len(sys.argv)>6 else 1
tag='x%d'%(T0%100000); wpid=sh(f"docker inspect -f '{{{{.State.Pid}}}}' {W}")
RW={'refuse':'OUTPUT -p tcp --dport 5432 -j REJECT --reject-with tcp-reset','silent':'OUTPUT -p tcp --dport 5432 -j DROP'}
def rule(op): sh(f"nsenter -t {wpid} -n iptables -{op} {RW[how]}"+('' if op=='D' else '')); 
print('=== REPLIES worker database',how,secs,'s x',cuts,'· one chat',n,'replies every',gap,'ms')
sh(f"docker cp -q {S}replies.php {A}:/tmp/replies.php")
sh('docker stop -t 5 na-live-support-lanes-1')
sql("select count(pg_terminate_backend(pid)) from pg_stat_activity where datname='na_live_support' and state='idle' and query_start < now()-interval '20 seconds'")
lanes=subprocess.Popen(f"docker exec -e TELEGRAM_API_BASE=http://mock-telegram:8081 {A} sh -c 'echo $$ > /tmp/lanes.pid; exec php artisan lanes:work --tenant={ctx['tenant']}'",shell=True,stdout=open(S+'lanes.out','w'),stderr=subprocess.STDOUT)
time.sleep(12)
sh(f"docker exec {A} curl -s -X DELETE http://mock-telegram:8081/_recorded")
c=subprocess.Popen(f"docker exec {A} php /tmp/replies.php {ctx['tenant']} {chat} {n} {gap} {tag}",shell=True,stdout=subprocess.PIPE,stderr=subprocess.STDOUT,text=True)
time.sleep(4)
for i in range(cuts):
    if how in RW and secs: rule('I'); say('WORKER: DATABASE AWAY',how); time.sleep(secs); rule('D'); say('WORKER: DATABASE BACK'); time.sleep(6)
say(c.communicate()[0].strip()[-300:])
def sent(): return [x['params']['text'].split()[-1] for x in json.loads(sh(f"docker exec {A} curl -s http://mock-telegram:8081/_recorded"))['calls'] if x['method']=='sendMessage' and tag in x['params'].get('text','')]
end=time.time()+100
while time.time()<end and len(set(sent()))<n: time.sleep(1)
time.sleep(4); got=sent(); want=['r%03d'%i for i in range(1,n+1)]
say('SENT',len(got),'of',n,'| missing',[x for x in want if x not in got],'| twice',sorted({x for x in got if got.count(x)>1}),'| out of order',[(a,b) for a,b in zip(got,got[1:]) if a>b])
say('states',sql(f"select string_agg(s||' '||c,', ') from (select delivery_state s,count(*) c from messages where body like '%{tag}%' group by 1) x"))
sh(f"docker exec {A} sh -c 'kill $(cat /tmp/lanes.pid)'"); lanes.wait(30); sh('docker start na-live-support-lanes-1')
