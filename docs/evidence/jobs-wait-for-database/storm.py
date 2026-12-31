# live traffic of several chats, the database goes away in the middle; at the end: once, in order, ticket + queue + list row
import sys
from dbaway import *
import random,concurrent.futures as cf
how,secs,base,chats=sys.argv[1],int(sys.argv[2]),int(sys.argv[3]),int(sys.argv[4]); watch=int(sys.argv[5]) if len(sys.argv)>5 else 60
print('=== STORM',how,secs,'s ·',chats,'chats · workers',sh(f"docker exec {W} sh -c 'printenv APP_MAINTENANCE_DRIVER APP_MAINTENANCE_STORE | tr \"\\n\" \" \"; grep -l horizon:work /proc/[0-9]*/cmdline | wc -l'"))
accepted={base+i:[] for i in range(chats)}; refused=0; stop=False; lock=threading.Lock(); u=[uid]
def send(chat,n):
    global refused
    with lock: u[0]+=1; me=u[0]
    text=f'[FIXTURE] m{n:03d}'
    body=json.dumps({'update_id':me,'message':{'message_id':me,'from':{'id':chat,'is_bot':False,'first_name':'Fixture','username':f'fixture_{chat}'},'chat':{'id':chat,'type':'private'},'date':int(time.time()),'text':text}})
    for tryno in range(400):
        r=sh(f"curl --cacert {S}dev-ca.crt -s -o /dev/null -m 60 -w '%{{http_code}}' -H 'Content-Type: application/json' -H 'X-Telegram-Bot-Api-Secret-Token: {ctx['secret']}' -d '{body}' https://localhost/api/webhooks/telegram/{ctx['key']}")
        if r[-3:]=='202': 
            with lock: accepted[chat].append(text[10:]); return True
        refused+=1; time.sleep(3)   # Telegram sends the SAME update again, and holds the later ones of the bot
    return False
def talk(chat):
    n=0
    while not stop:
        n+=1; send(chat,n); time.sleep(random.uniform(0.15,0.6))
sh(f"docker cp -q {A}:/certs/dev-ca.crt {S}dev-ca.crt")
sql("select count(pg_terminate_backend(pid)) from pg_stat_activity where datname='na_live_support' and state='idle' and query_start < now()-interval '2 minutes'"); time.sleep(12)
def sess(): return sql("select count(*) from pg_stat_activity")
print('server sessions before',sess())
ex=cf.ThreadPoolExecutor(chats); fs=[ex.submit(talk,c) for c in accepted]
def workers(): return set(sh(f"docker exec {W} sh -c 'grep -l horizon:work /proc/[0-9]*/cmdline 2>/dev/null'").split())
time.sleep(8); t=time.time(); before=workers()
if how in RULE:
    away(how)
    if 'deploy' in sys.argv:
        time.sleep(secs/2); say('HORIZON STOPPED in the wait (SIGTERM, 60 s to end)'); b=time.time(); sh(f'docker stop -t 60 {W}',90); say('stopped after %.1f s, exit'%(time.time()-b),sh(f"docker inspect -f '{{{{.State.ExitCode}}}}' {W}"),'queue',queue()); sh(f'docker start {W}'); say('new workers start')
        time.sleep(secs/2)
    else: time.sleep(secs)
    back(how)
elif how=='restart': say('POSTGRES RESTART'); say(sh(f'docker restart -t 30 {P}',200)); pid=sh(f"docker inspect -f '{{{{.State.Pid}}}}' {P}"); sh(f'for i in $(seq 60); do docker exec {P} pg_isready -q && break; sleep 1; done'); say('ready')
elif how=='crash': say('POSTGRES KILLED (recovery at the start)'); sh(f'docker kill -s KILL {P}; sleep {secs}; docker start {P}; for i in $(seq 90); do docker exec {P} pg_isready -q && break; sleep 1; done',200); say('ready')
say('worker processes before',len(before),'now',len(workers()),'the same ones',len(before&workers()))
say('server sessions now',sess()); time.sleep(8); stop=True; [f.result() for f in fs]; say('traffic ended; accepted',sum(map(len,accepted.values())),'refused tries',refused)
for _ in range(watch):
    q=queue(); left=sum(int(v.split()[1]) for k,v in q.items() if 'line' not in k)
    if not left: break
    time.sleep(1)
say('telegram-in empty')
for _ in range(90):
    ks=[k for k in rq('--scan').split() if 'queues:' in k and not k.endswith((':notify',':line',':delayed','search'))]
    if not ks: break
    time.sleep(1)
time.sleep(5); say('all queues but search empty')
bad=0; inv=0
for chat,texts in accepted.items():
    got=[x for x in sql(f"select substr(m.body,11) from messages m join conversations c on c.id=m.conversation_id where c.external_chat_id='{chat}' and m.direction='in' order by m.created_at, m.id").split('\n') if x]
    miss=[x for x in texts if x not in got]; twice=len(got)-len(set(got)); k=sum(1 for a,b in zip(got,got[1:]) if a>b); inv+=k
    if miss or twice or k: bad+=1; print('   chat',chat,'missing',miss,'twice',twice,'out of order',k, [ (a,b) for a,b in zip(got,got[1:]) if a>b][:4])
print('CHATS',chats,'bad',bad,'inversions',inv)
print('TICKETS (chat count | has ticket | queue | list row | more than one open):',sql(f"select count(distinct c.id), count(distinct t.conversation_id), count(distinct t.conversation_id) filter (where t.queue_id is not null), count(distinct l.ticket_id), (select count(*) from (select conversation_id from tickets t2 join conversations c2 on c2.id=t2.conversation_id where c2.external_chat_id::bigint between {base} and {base+chats-1} group by 1 having count(*)>1) x) from conversations c left join tickets t on t.conversation_id=c.id left join ticket_list_items l on l.ticket_id=t.id where c.external_chat_id::bigint between {base} and {base+chats-1}"))
print('OUT: replies per chat',sql(f"select string_agg(n::text,',') from (select count(m.id) n from conversations c left join messages m on m.conversation_id=c.id and m.direction='out' and m.kind<>'note' where c.external_chat_id::bigint between {base} and {base+chats-1} group by c.id) x"))
print(counts(),'| horizon',horizon()); print('all queues',{k.split('queues:')[1]:rq('type',k) for k in rq('--scan').split() if 'queues:' in k and 'notify' not in k and ':line' not in k})
