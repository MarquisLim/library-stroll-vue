// The same read-only renderer runs in the admin view and the disconnected export.
(() => {
    const $ = id => document.getElementById(id)
    const data = JSON.parse($('report').textContent)
    const panel = $('panel')
    const methods = {
        M0:'M0 · Исходные', M1:'M1 · Нормализация', M2:'M2 · Ключевые слова', M3:'M3 · Dense + Vision',
        title_tags:'Название и теги', lexical:'Лексический', hybrid:'Hybrid', reserve:'Intelligent / Reserve',
        first:'Первые N', mmr:'MMR · λ = 0,65'
    }
    const reasons = {
        M0:'Близость векторов запроса и полей импорта.', M1:'Векторный поиск после нормализации текста.',
        M2:'К полям M1 добавлены ключевые слова TF-IDF.', M3:'К полям M2 добавлены визуальные признаки.',
        title_tags:'Совпадение слов названия и тегов по BM25.', lexical:'BM25 по полному тексту M3.',
        hybrid:'Объединение рангов BM25 и Dense по RRF.', reserve:'Шесть первых позиций Hybrid защищены. До четырёх добавлений по атрибутам.'
    }
    const samples = {pilot:'Пилот', extension:'Расширение', development:'Разработка'}
    const languages = {all:'Оба языка',ru:'Русский',en:'Английский'}
    const series = {before:'До изменений',after:'После изменений',final_check:'Финальная проверка'}
    const cases = ['Жёлтый фон','Воробей на стебле','Мужчины в кепках','Уточнение про кепки']
    const names = {boats:'Два парусника у причала без людей',bike:'Красный велосипед слева от двери',city:'Ночной город в отражении лужи',
        title:'Название The Harvesters',author:'Автор Winslow Homer',owl:'Сова',moor:'Лодка, привязанная канатом к берегу',
        flower:'Цветок на чёрном фоне',train:'Фотография поезда',tower:'Мост перед башней',dogs:'Три собаки без поводков',
        lakes:'Горные озёра без людей',birds:'Птицы'}
    const fmt = (n, digits=2) => Number.isFinite(n) ? n.toLocaleString('ru-RU',{maximumFractionDigits:digits}) : '—'
    const sum = (rows,k) => rows.reduce((s,r)=>s+r[k],0)
    const unique = list => [...new Set(list)]
    const choices = (keys, labels) => Object.fromEntries(keys.map(key=>[key, labels[key] || key]))
    const selected = id => $(id).value
    const waiting = 'Ожидается разметка'
    let tab = 'search'
    function el(tag,parent,text,cls) {
        const element = document.createElement(tag)
        if (text != null) element.textContent = text
        if (cls) element.className = cls
        parent.append(element)
        return element
    }
    const note = (box,text,cls='note') => el('p',box,text,cls)
    function card(title,badge,subtitle) {
        const box = el('article',panel)
        const head = el('div',box,null,'heading')
        el('h2',head,title)
        if (badge) el('span',head,badge,'badge')
        if (subtitle) note(box,subtitle)
        return box
    }
    function select(node,entries,value) {
        node.replaceChildren()
        for (const [key,label] of Object.entries(entries)) node.add(new Option(label,key))
        if (Object.hasOwn(entries,value)) node.value=value
        node.disabled=node.length<2
    }
    function table(box,caption,columns,rows) {
        const wrap=el('div',box,null,'grid')
        wrap.tabIndex=0
        wrap.setAttribute('role','region')
        wrap.setAttribute('aria-label',caption)
        const t=el('table',wrap)
        t.setAttribute('aria-label',caption)
        const head=t.createTHead().insertRow()
        for (const label of columns) el('th',head,label).scope='col'
        const body=t.createTBody()
        for (const [name,...cells] of rows) {
            const row=body.insertRow()
            el('th',row,name).scope='row'
            for (const value of cells) el('td',row,value ?? '—')
        }
    }
    // The table always carries the same measurements for screen readers and print.
    function chart(box,labels,rows,max) {
        const plot=el('div',box)
        plot.setAttribute('aria-hidden','true')
        const legend=el('div',plot,null,'legend')
        labels.forEach(label=>el('span',legend,label))
        for (const [name,...values] of rows) {
            const row=el('div',plot,null,'row')
            el('span',row,name)
            const bars=el('div',row)
            for (const [n,label] of values) {
                const bar=el('div',bars,null,'bar')
                const track=el('div',bar,null,'track')
                if (Number.isFinite(n)) el('i',track).style.width=(100*n/(max||1))+'%'
                el('b',bar,label ?? fmt(n))
            }
        }
    }
    function historical() {
        const time=tab==='time'
        const rows=data.timings.filter(r=>time ? r.series===selected('sample') : r.series!=='final_check')
        const box=card(time?'Задержка проверки атрибутов':'Проверка всего каталога',
            'По сохранённому отчёту',time?series[selected('sample')]+' · Миллисекунды по 30 повторам. Первый запуск показан отдельно.':
            'Полные проходы по каталогу без отказа. Каждая строка включает 30 повторов одного запроса на версию.')
        if (time) {
            chart(box,['p50, мс','p95, мс'],rows.map(r=>[cases[r.case],[r.p50],[r.p95]]),Math.max(...rows.map(r=>r.p95)))
            note(box,'Максимум четырёх p95 — '+fmt(Math.max(...rows.map(r=>r.p95)))+' мс. Тайм-аутов — '+sum(rows,'timeouts')+' из '+sum(rows,'n')+'.','panel-note')
            table(box,'Время проверки',['Запрос','Первый, мс','p50, мс','p95, мс','Тайм-ауты','Полные'],
                rows.map(r=>[cases[r.case],fmt(r.first),fmt(r.p50),fmt(r.p95),r.timeouts,r.complete+' / '+r.n]))
        } else {
            const totals=['before','after'].map(s=>rows.filter(r=>r.series===s))
            const lines=totals[0].map(r=>[cases[r.case],...totals.map(list=>list.find(x=>x.case===r.case))])
            chart(box,['После изменений','До изменений'],lines.map(([name,b,a])=>[name,[a.complete,a.complete+' / '+a.n],[b.complete,b.complete+' / '+b.n]]),30)
            note(box,totals.map(list=>sum(list,'complete')+' из '+sum(list,'n')).join(' → ')+' полных проходов. Это показатель выполнения проверки. Релевантность выдачи оценивается отдельно.','panel-note')
            table(box,'Полные проходы и тайм-ауты',['Запрос','До','После','Тайм-ауты до','Тайм-ауты после'],
                lines.map(([name,b,a])=>[name,b.complete+' / '+b.n,a.complete+' / '+a.n,b.timeouts,a.timeouts]))
        }
        note(box,'Этап 4 · В двух последних строках одно намерение про кепки. Сравнение с LS5 отключено из-за разных протоколов измерения.')
    }
    function compare(rows) {
        const list=data.comparisons.filter(q=>rows.some(r=>r.group===q.group && r.lang===q.lang))
        if (!list.length) return
        const box=card('Две выдачи рядом','Первые 5','Номер обозначает одну работу только в пределах запроса. Зелёным выделены общие работы. Порядок слева направо соответствует рангу.')
        const controls=el('div',box,null,'choices')
        const inputs=['Запрос','Слева','Справа'].map(title=>el('select',el('label',controls,title)))
        select(inputs[0],Object.fromEntries(list.map((q,i)=>[i,(names[q.group]||q.group)+' · '+q.lang.toUpperCase()])),0)
        const options=choices(activeMethods(),methods)
        const left=selected('method')==='all'?tab==='meta'?'M0':'hybrid':selected('method')
        select(inputs[1],options,left)
        select(inputs[2],options,left==='M3' ? (tab==='meta'?'M0':'hybrid') : 'M3')
        const columns=el('div',box,null,'columns')
        function update() {
            columns.replaceChildren()
            const q=list[inputs[0].value]
            for (const i of [1,2]) {
                const key=inputs[i].value
                const actual=data.results.find(r=>r.group===q.group && r.lang===q.lang && r.method===key)?.actual
                const col=el('div',columns,null,'column')
                el('h3',col,methods[key])
                const pair=el('div',col,null,'pair')
                for (const id of q.ranking[key]) el('strong',pair,'№ '+id,q.ranking[inputs[3-i].value].includes(id)?'match':'')
                if (!q.ranking[key].length) note(col,'Пустая выдача. Нет совпадений по словам.')
                note(col,actual!==key?'Нет локального плана. Использован Hybrid.':reasons[key])
            }
        }
        controls.onchange=update
        update()
    }
    function paired(rows) {
        const p=data.pairs.find(r=>r.lang===selected('lang') && r.sample===selected('sample'))
        if (!p) return card('Парная разность M3 − M0','Вне оценки','Запросы разработки исключены из независимой оценки.')
        const box=card('Парная разность M3 − M0','nDCG@10')
        if (rows.some(r=>r.checksum!==data.checksum) || p.excluded.some(r=>r.reason==='incompatible'))
            return note(box,'Разность отключена. Снимки корпуса несовместимы.','panel-note')
        note(box,(p.delta==null?waiting:'Средняя разность '+fmt(p.delta,5))+' · Полных групп '+p.groups+' из '+(p.groups+p.omittedGroups)+
            ' · Пар '+p.pairs.length+' · Исключено '+p.excluded.length,'panel-note')
        if (p.groups) note(box,'Улучшение / ухудшение / без изменений — '+[p.better,p.worse,p.equal].join(' / ')+
            (p.interval?' · 95% ДИ ['+p.interval.map(n=>fmt(n,5)).join(', ')+']':' · Меньше 10 групп. Интервал не вычисляется.'))
        if (p.pairs.length) table(box,'Парные разности',['Запрос','Язык','Δ nDCG@10'],p.pairs.map(r=>[names[r.group],r.lang,fmt(r.delta,5)]))
        if (p.excluded.length) note(box,'Исключения по причинам — '+unique(p.excluded.map(r=>r.reason)).map(k=>
            (({zero_idcg:'нулевой IDCG',incomplete:'неполная разметка',missing:'нет пары'})[k]||k)+' ('+p.excluded.filter(r=>r.reason===k).length+')').join(', '))
    }
    function activeMethods() {
        return tab==='meta'?['M0','M1','M2','M3']:['title_tags','lexical','M3','hybrid','reserve']
    }
    function research() {
        const rows=data.results.filter(r=>r.series==='MS' && r.sample===selected('sample') &&
            (selected('lang')==='all' || r.lang===selected('lang')) && activeMethods().includes(r.method))
        const list=activeMethods().filter(k=>selected('method')==='all'||k===selected('method'))
        const summary=list.map(k=>data.summary.find(s=>s.method===k && s.lang===selected('lang') && s.sample===selected('sample')))
        const hasScores=summary.some(s=>s.values.ndcg.n)
        const box=card(tab==='meta'?'Состав метаданных':'Методы поиска',hasScores?'nDCG@10':waiting,
            'LS5 · '+samples[selected('sample')]+' · '+languages[selected('lang')]+' · '+unique(rows.map(r=>r.group)).length+' смысловых групп. Пул объединяет первые '+data.depth+' результатов всех методов.')
        const comparable=rows.every(r=>r.checksum===data.checksum)
        if (!comparable) note(box,'Снимки несовместимы. Общее сравнение отключено.','panel-note')
        else if (hasScores) chart(box,['Среднее по доступным запросам · шкала 0–1'],summary.map(s=>[methods[s.method],[s.values.ndcg.average,fmt(s.values.ndcg.average,4)]]),1)
        const pools=rows.filter(r=>r.method===list[0])
        note(box,'Размечено '+sum(pools,'judged')+' из '+sum(pools,'pool')+' пар запрос–работа · Без ответа '+sum(pools,'missing')+' · Не уверены '+sum(pools,'unknown'))
        const value=m=>m.n?fmt(m.average,4)+' ('+m.n+')':'—'
        table(box,'Качество по методам',['Метод','Запросы','nDCG@10','Hit@10','MRR','Recall@10','Recall@20','P@5','IDCG = 0'],
            summary.map(s=>[methods[s.method],s.n,...['ndcg','hit','mrr','recall10','recall20','precision5'].map(k=>value(s.values[k])),s.zeroIdcg]))
        note(box,'В скобках число валидных запросов. Прочерк означает, что оценка не определена. Полнота относится к размеченному пулу. P@5 учитывает только показанные работы.')
        if (tab==='meta') paired(rows)
        else {
            const reserve=rows.filter(r=>r.method==='reserve')
            if (list.includes('reserve')) note(box,'Переход Reserve → Hybrid из-за отсутствия плана — '+reserve.filter(r=>r.actual==='hybrid').length+' из '+reserve.length+'. Такие строки исключены из оценки Reserve.','panel-note')
        }
        if (comparable) compare(rows)
    }
    function collections() {
        const rows=data.collections
        const key=selected('method')
        const box=card('Сколько работ удалось собрать','Разработка · RU','Подтверждение по правилам алгоритма до перестановки. Оба метода получают один и тот же пул.')
        const title=r=>names[r.group]+' · '+r.size
        chart(box,['Включено','Запрошено'],rows.map(r=>[title(r),[r.selected],[r.size]]),Math.max(...rows.map(r=>r.size)))
        note(box,'Без подтверждённых кандидатов сравнить перестановки нельзя. Дистанция между работами не измеряет предпочтения участников.','panel-note')
        const keys=key==='all'?['first','mmr']:[key]
        table(box,'Объём и разнообразие',['Подборка','Пул','Допущено','Неясно','Включено','Недобор','Дубли',...keys.map(k=>'D · '+methods[k])],
            rows.map(r=>[title(r),r.available,r.eligible,r.unknown,r.selected,r.shortfall,r.duplicates,...keys.map(k=>fmt(r.diversity[k],4))]))
        note(box,'D — средняя попарная дистанция. Замены и принятие требуют наблюдений участников.')
        const evals=data.results.filter(r=>r.series==='C'&&keys.includes(r.method))
        if (evals.some(r=>r.compliance!=null)) table(box,'Ручная оценка',['Подборка','Метод','Соответствие','Работ'],
            evals.map(r=>[title(r),methods[r.method],fmt(r.compliance,4),r.n]))
        else note(box,'Соответствие условиям по оценкам людей · '+waiting)
    }
    function durations() {
        const rows=data.results.filter(r=>r.series==='MS' && r.sample===selected('sample') &&
            (selected('lang')==='all'||r.lang===selected('lang')) && (selected('method')==='all'||r.method===selected('method')))
        const stats=unique(rows.map(r=>r.method)).map(k=>{
            const group=rows.filter(r=>r.method===k)
            const sorted=group.filter(r=>!r.first && r.method===r.actual && Number.isFinite(r.ms)).map(r=>r.ms).sort((a,b)=>a-b)
            const at=p=>sorted[Math.ceil(sorted.length*p)-1]
            return [methods[k],at(.5),at(.95),sorted.length,group.length,group.find(r=>r.first)?.ms,group.filter(r=>r.method!==r.actual).length]
        })
        const box=card('Локальный шаг ранжирования',samples[selected('sample')]+' · '+languages[selected('lang')],
            'Ближайший ранг по первичным временам, мс. Эмбеддинги готовы заранее. Hybrid измеряет слияние, Reserve — добавление кандидатов. Полное время ответа и тайм-ауты здесь не измерялись.')
        chart(box,['p50, мс','p95, мс'],stats.map(([k,a,b])=>[k,[a,fmt(a,4)],[b,fmt(b,4)]]),Math.max(0,...stats.map(r=>r[2]??0)))
        table(box,'Локальные длительности',['Шаг','p50, мс','p95, мс','Включено','Первый, мс','Переходы на Hybrid'],
            stats.map(([k,a,b,n,total,first,fail])=>[k,fmt(a,4),fmt(b,4),n+' / '+total,fmt(first,4),fail]))
        note(box,'Исключены первый замер серии и переходы на другой метод. Прочерк означает отсутствие подходящих наблюдений.')
    }
    function diagnostics() {
        const box=card('Проверка условий','LS5 · Все выборки','Отдельная диагностика по всему запуску, без фильтров ранжирования. Неизвестный статус не означает ошибку.')
        table(box,'Проверка условий по двум сериям',['Серия','Проверено людьми','Неясно','Подтверждено алгоритмом','Ложные / проверенные','Пропуски'],
            [data.verification,data.development.verification].map((v,i)=>[i?'Диалог · разработка':'Пул поиска',
                v.reviewed+' / '+v.n,v.unknown,v.confirmed,v.reviewedConfirmed?v.falsePositive+' / '+v.reviewedConfirmed:'—',v.missed]))
        note(box,'Без локального плана — '+data.noPlan+' из '+data.verification.n+' пар в пуле поиска. '+(data.verification.reviewed?'':'Для проверки ошибок нужны ответы людей.'))
        const failure=data.development.answers.find(a=>a.group==='regression-3' && a.state==='insufficient_evidence')
        if (failure) note(box,'«Два человека без очков» · Недостаточно свидетельств. Показано работ — '+failure.displayed+
            '. Требуется подтвердить число людей и отсутствие очков у каждого. Отказ не доказывает, что подходящих работ в каталоге нет.','panel-note')
    }
    function assessment() {
        const a=data.annotations
        const box=card('Независимая оценка','LS5 · Весь запуск',
            'Обработано после разбора спорных ответов — '+fmt(a.resolved)+' из '+fmt(a.total)+'. Включены ответы «не уверен».')
        table(box,'Ответы оценщиков',['Первая оценка','Вторая оценка','Расхождения','Разобрано','Ждут решения'],
            [[a.primary,a.secondary,a.disagreements,a.adjudicated,a.disagreements-a.adjudicated]])
        const p=data.participants
        if (!p?.sessions) {
            note(box,'Наблюдений участников пока нет. Автоматические проверки интерфейса не входят в эту выборку.','panel-note')
            return
        }
        note(box,'Участников — '+fmt(p.participants)+'. Наблюдений — '+fmt(p.sessions)+'. Время приведено отдельно для каждого сценария.')
        const tasks={gallery:'Галерея',refine:'Уточнение',compare:'Сравнение',...names}
        const variants={...methods,manual:'Вручную',vector:'Векторы',tags:'Теги'}
        const scenarios=p.scenarios??[]
        const definitions={
            U:['Задания интерфейса',['Успех','Понимание','Ошибок в среднем'],['success','understood','errors']],
            C:['Работа с подборками',['Принятие','Замен в среднем'],['accepted','replacements']],
            R:['Рекомендации',['Правдивость объяснения'],['truthful']],
        }
        for (const [series,[title,labels,keys]] of Object.entries(definitions)) {
            const rows=scenarios.filter(row=>row.series===series)
            if (!rows.length) continue
            el('h3',box,title)
            table(box,title,['Задача','Метод','N','p50, мс','p95, мс',...labels],rows.map(row=>[
                [tasks[row.task]??row.task,row.size].filter(Boolean).join(' · '),variants[row.method]??row.method,
                row.n,fmt(row.p50),fmt(row.p95),...keys.map(key=>{
                    const value=row.metrics[key].average
                    return ['errors','replacements'].includes(key)?fmt(value):fmt(value*100,1)+'%'
                }),
            ]))
        }
    }
    function render() {
        panel.replaceChildren()
        const archive=selected('run')==='stage4'
        $('stamp').textContent=(archive?'Этап 4':'LS5')+' · '+fmt(archive?data.archiveCount:data.count)+' работ'
        $('foot').textContent=archive?'Источник — stage-4-metrics.json · attribute. Исходные квантили перенесены без объединения.':
            [data.id,data.at,data.sha.slice(0,7),data.checksum.slice(0,12),data.model,'seed '+data.seed].join(' · ')
        if (archive) historical()
        else if (tab==='collections') collections()
        else if (tab==='time') { durations(); diagnostics(); assessment() }
        else research()
    }
    function configure() {
        const archive=selected('run')==='stage4'
        const fixed=archive||tab==='collections'
        select($('lang'),archive?{mixed:'RU и EN · отчёт'}:fixed?{ru:'Русский'}:languages,'all')
        const keys=tab==='collections'?['first','mmr']:tab==='time'?Object.keys(reasons):activeMethods()
        select($('method'),archive?{attribute:'Атрибуты'}:{all:'Все методы',...choices(keys,methods)},'all')
        select($('sample'),archive?tab==='time'?series:{paired:'До и после'}:fixed?{development:'Разработка'}:samples,
            archive?'final_check':'pilot')
        render()
    }
    function open(key) {
        tab=key
        document.querySelectorAll('[data-tab]').forEach(b=>b.setAttribute('aria-pressed',b.dataset.tab===key))
        const runs={ls5:'LS5 · Эксперимент'}
        if (tab==='time'||tab==='search') runs.stage4='Этап 4 · Отчёт'
        select($('run'),runs,data.annotations.resolved===0?'stage4':'ls5')
        configure()
    }
    for (const button of document.querySelectorAll('[data-tab]')) button.onclick=()=>open(button.dataset.tab)
    $('filters').onchange=e=>e.target.id==='run'?configure():render()
    $('theme').onclick=()=>document.documentElement.classList.toggle('dark')
    $('present').onclick=()=> $('present').setAttribute('aria-pressed',document.body.classList.toggle('presenting'))
    $('print').onclick=()=>window.print()
    document.addEventListener('keydown',e=>{
        if (e.key==='Escape') {
            const menu=document.querySelector('.actions details[open]')
            if (menu) { menu.open=false; menu.querySelector('summary').focus() }
            else if (document.body.classList.contains('presenting')) $('present').click()
        }
    })
    document.addEventListener('click',e=>{
        const menu=document.querySelector('.actions details[open]')
        if (menu && (!menu.contains(e.target)||e.target.closest('a'))) menu.open=false
    })
    open(tab)
})()
