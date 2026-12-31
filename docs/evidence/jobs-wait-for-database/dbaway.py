import json,subprocess,sys,time,threading
S='./'; A='na-live-support-app-1'; P='na-live-support-postgres-1'; W='na-live-support-worker-1'
ctx=json.load(open(S+'dbaway-ctx.json')); T0=time.time(); uid=int(T0)%100000000*10
def sh(c,t=120): 
    r=subprocess.run(c,shell=True,capture_output=True,text=True,timeout=t); return (r.stdout+r.stderr).strip()
def say(*a): print('%6.1f s'%(time.time()-T0),*a,flush=True)
pid=sh(f"docker inspect -f '{{{{.State.Pid}}}}' {P}")
RULE={'refuse':'-p tcp --dport 5432 -j REJECT --reject-with tcp-reset','silent':'-p tcp --dport 5432 -j DROP'}
def away(how): sh(f"nsenter -t {pid} -n iptables -I INPUT {RULE[how]}"); say('DATABASE AWAY',how)
def back(how): sh(f"nsenter -t {pid} -n iptables -D INPUT {RULE[how]}"); say('DATABASE BACK')
n=[0]
def post(text,chat=900000777,t=45):
    n[0]+=1; u=uid+n[0]
    body=json.dumps({'update_id':u,'message':{'message_id':u,'from':{'id':chat,'is_bot':False,'first_name':'Fixture','username':'fixture_dbaway'},'chat':{'id':chat,'type':'private'},'date':int(time.time()),'text':text}})
    b=time.time(); r=sh(f"docker exec {A} curl --cacert /certs/dev-ca.crt -s -o /dev/null -m {t} -w '%{{http_code}}' -H 'Content-Type: application/json' -H 'X-Telegram-Bot-Api-Secret-Token: {ctx['secret']}' -d '{body}' https://localhost/api/webhooks/telegram/{ctx['key']}")
    say('WEBHOOK',text,'-> HTTP',r,'in %.1f s'%(time.time()-b)); return r
def rq(*a): return sh("docker exec na-live-support-redis-durable-1 redis-cli "+' '.join(a))
def sql(q): return sh(f"docker exec {P} psql -U postgres -d na_live_support -At -c \"{q}\"")
def queue():
    ks=[k for k in rq('--scan').split('\n') if 'queues:telegram-in' in k and 'notify' not in k]
    return {k.split('queues:')[1]:rq('type',k)+' '+(rq('llen',k) if rq('type',k)=='list' else rq('zcard',k)) for k in ks}
def stored(chat=900000777): return sql(f"select string_agg(m.body||' @'||to_char(m.created_at,'HH24:MI:SS'),' | ' order by m.id) from messages m join conversations c on c.id=m.conversation_id where c.external_chat_id='{chat}' and m.direction='in'")
def counts(): return 'dead letters '+sql("select count(*)||' '||coalesce(string_agg(status,','),'') from message_dead_letters")+' · failed_jobs '+sql("select count(*)||' '||coalesce(string_agg(distinct payload::json->>'displayName',', '),'') from failed_jobs")
def horizon():
    ids=rq('--scan','--pattern','*failed_jobs*').split(); return ' '.join(f"{i}={rq('zcard',i)}" for i in ids) or 'none'
