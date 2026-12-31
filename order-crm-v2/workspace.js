/* Private operator tasks. Only the confirmed Zoho send action contacts buyers. */
(() => {
  'use strict'
  const states = {new:'Без задачи', manual:'В работе', waiting:'Ждём ответа', resolved:'Решено'}
  const events = {
    order_draft:'Состав сохранён в CRM', order_discard:'Черновик состава удалён',
    customer_reply:'Клиент ответил',handoff:'Передача поставщику', preference:'Предпочтение сохранено', etsy_draft:'Черновик сохранён', etsy_sent:'Отправка отмечена вручную',
    note:'Заметка сохранена', take:'Взято в работу', remind:'Срок проверки назначен',
    wait:'Зафиксировано ожидание', resolve:'Задача закрыта', reopen:'Задача открыта снова'
  }
  const drafts = new Map()
  const pending = new Set()
  const now = () => Math.floor(Date.now()/1000)
  const stamp = seconds => new Date(seconds*1000).toLocaleString('ru-RU', {
    dateStyle:'short', timeStyle:'short', timeZone:'Europe/Paris'
  })
  function el(tag, text, cls){
    const node = document.createElement(tag)
    if(text != null) node.textContent = text
    if(cls) node.className = cls
    return node
  }
  const style = el('style', `
    .crm-work .edit-line{display:grid;grid-template-columns:minmax(0,1fr) 64px auto;gap:6px;align-items:center;margin:10px 0}
    .crm-work .edit-line small{grid-column:1/-1;overflow-wrap:anywhere}
    .crm-work .edit-line input{box-sizing:border-box;min-width:0;width:100%;font-size:16px;padding:9px 5px;border:1px solid var(--line);border-radius:8px}
    .crm-work .edit-line button{font-size:14px;color:var(--accent)}
    [data-handoff-controls][hidden]{display:none!important}
    .crm-work .edit-line .catalog{grid-column:1/-1;margin:0;border:0}
    .crm-work .edit-line .product-choice{background:var(--soft);border-radius:8px;padding:8px;text-align:left;overflow-wrap:anywhere}
    .crm-work .catalog .options{margin:0 0 8px}
    .crm-work .catalog .options button{flex:1 1 70px}
    .crm-work .catalog-results button{display:block;width:100%;text-align:left;padding:10px 0;overflow-wrap:anywhere;color:inherit}
    .crm-work .catalog-results .category{color:var(--accent)}
    .crm-work .catalog-trail{font-size:14px;overflow-wrap:anywhere}
    .crm-work .catalog-trail button{margin-right:8px}
    .crm-work .catalog-results button+button{border-top:1px solid var(--line)}
    .billing .panel{display:grid;gap:12px;overflow-wrap:anywhere}
    .billing button,.billing a{min-height:44px;display:grid;align-items:center;text-align:center}
    .crm-work .panel{padding:14px}
    .return-line{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:10px 0;border-bottom:1px solid var(--line)}
    .return-line input{flex:0 0 74px;width:74px;padding:10px}
    .return-line b{min-width:0;overflow-wrap:anywhere}
    .return-work .unit{min-width:0}
    .return-work .return-product{display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}
    .return-work .panel>details:first-child{margin:0;border:0;padding:0}
    .return-work .panel summary{padding:5px 0}
    .return-work .panel>p{white-space:pre-wrap}
    .return-work .panel>.signal{margin:0 6px 6px 0}
    .return-work select{min-height:44px}
    .return-work input{margin-bottom:4px}
    .return-work .order-mail .reply-tools{border:0;padding:0}
    .return-work .order-mail .feedback:empty{display:none}
    .return-work .order-mail .mail-entry{padding:4px 0}
    .return-work .order-mail .mail-meta{display:flex;align-items:center;justify-content:space-between;gap:6px}
    .return-work .order-mail .mail-meta button{color:var(--accent);font-size:13px;font-weight:600;white-space:nowrap}
    .return-work .order-mail .mail-meta small{font-size:12px}
    .return-work .order-mail .mail-current .event{padding-top:0}
    .return-work .order-mail .mail-entry .event{margin:0}
    .return-work .order-mail .mail-editor{padding-bottom:0}
    .return-work .order-mail button{min-height:44px}
    .return-work .order-mail .reply-preview small{color:var(--accent)}
    .return-work .order-mail .mail-history{margin-top:14px}
    .return-work .order-mail .mail-editor textarea{line-height:1.4}
    .crm-work .order-mail{margin:0;padding:0;border:0;overflow-wrap:anywhere}
    .order-mail .reply-tools{margin:10px 0;padding:10px;border:1px solid var(--line);border-radius:14px}
    .order-mail .reply-tools select{width:100%;min-height:44px}
    .order-mail .reply-tools small{display:block;margin-top:8px}
    .order-mail .reply-preview:not(:empty){border-top:1px solid var(--line);margin-top:12px}
    .order-mail .mail-entry,.order-mail .mail-editor:not(:empty){border-top:1px solid var(--line);margin-top:12px;padding:12px 0}
    .order-mail b,.order-mail small{display:block;margin:6px 0}
    .order-mail .event{max-height:42vh;overflow:auto;unicode-bidi:plaintext}
    .order-mail .mail-editor .event{max-height:none}
    .order-mail .mail-list{max-height:46vh;overflow:auto;overscroll-behavior:contain}
    .order-mail .mail-list:empty{display:none}
    .crm-work .order-mail .mail-bubble{border:0;border-radius:16px 16px 16px 4px;background:var(--soft);width:92%;padding:10px 12px;box-sizing:border-box;overflow-wrap:anywhere}
    .crm-work .order-mail .mail-bubble.sent{margin-left:auto;background:#edebff;color:#23213c;border-radius:16px 16px 4px 16px}
    .order-mail .mail-bubble .event{margin:0;white-space:pre-wrap}
    .order-mail .mail-bubble .options button{padding:4px;min-height:44px;background:transparent;color:var(--accent)}
    .order-mail .mail-translate{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
    .order-mail .mail-translate select{flex:1 1 98px;width:auto;margin:0;min-height:44px}
    .order-mail .mail-translate button{flex:1 1 128px;color:var(--accent);min-height:44px;font-weight:600}
    .order-mail .mail-translate+small{font-size:13px;color:var(--muted)}
    .order-mail .mail-editor .options button{min-height:44px}
    .order-mail .mail-editor textarea{line-height:1.45;box-sizing:border-box;width:100%;font-size:16px}
    .order-mail .mail-private{background:var(--soft);border-radius:14px;padding:10px}
    .order-mail .mail-private .options{flex-wrap:wrap}
    .order-mail .mail-private button{white-space:normal;overflow-wrap:anywhere;min-height:44px}
    .order-mail .mail-editor .event{white-space:pre-wrap;overflow-wrap:anywhere}
    .order-mail .mail-editor textarea{scroll-margin-block:86px 120px}
    .crm-work .options{display:flex;gap:8px;flex-wrap:wrap;margin-top:8px}
    .crm-work .options button{flex:1 1 105px;background:var(--soft);border-radius:12px;padding:8px;font-size:14px}
    .crm-work .options button.primary{background:var(--accent);color:white}
    .crm-work button:disabled{opacity:.5}
    .crm-work textarea,.crm-work select{width:100%;min-width:0;font:inherit;font-size:16px;padding:10px;border:1px solid #ded9d3;border-radius:12px;background:white;color:inherit;margin-top:6px;resize:vertical}
    .crm-work details{margin-top:8px;border-top:1px solid var(--line);padding-top:6px}
    .crm-work summary{color:var(--accent);font-weight:600;cursor:pointer;padding:10px 0}
    .crm-work .event{padding:8px 0;white-space:pre-wrap}
    .crm-work .event+.event{border-top:1px solid var(--line)}
    .crm-work .feedback:not(:empty){margin-top:8px;color:#216342;font-size:14px}
    .crm-work .warning{color:#96351d!important}
  `)
  document.head.append(style)

  function button(label, fn, cls){
    const b = el('button',label,cls)
    b.type = 'button'
    b.addEventListener('click',fn)
    return b
  }
  function section(title,...children){
    const d = el('details')
    d.append(el('summary',title),...children)
    return d
  }
  function field(label, value, changed){
    const area = el('textarea')
    area.setAttribute('aria-label',label)
    area.placeholder = label
    area.autocomplete = 'off'
    area.maxLength = 1000
    area.rows = 3
    area.value = value || ''
    area.addEventListener('input',()=>changed(area.value))
    return area
  }
  // Short and expanded variants share one question. The Russian preview is separate
  // from the editable buyer text, including when the draft is copied or saved.
  const messages = {
    shortage:['Нет в наличии',
      ['If your chosen item is unavailable, would you like a similar alternative?', 'Please tell us which colors or materials would suit your project.'],
      ['Falls Ihr Wunschartikel nicht verfügbar ist, möchten Sie eine Alternative?', 'Welche Farben oder Materialien passen zu Ihrem Projekt?'],
      ['Si votre article est indisponible, souhaitez-vous une alternative similaire ?', 'Quelles couleurs ou matières conviendraient à votre projet ?'],
      ['Если выбранного товара нет в наличии, подобрать похожий?', 'Какие цвета или материалы подойдут для вашего проекта?']],
    quantity:['Не хватает количества',
      ['If the full quantity is unavailable, would you prefer fewer units or an alternative?', 'How many do you need at a minimum?'],
      ['Falls die gewünschte Menge nicht verfügbar ist, möchten Sie weniger Stück oder eine Alternative?', 'Welche Mindestmenge benötigen Sie?'],
      ['Si la quantité demandée est indisponible, préférez-vous une quantité réduite ou une alternative ?', 'De combien d’unités avez-vous besoin au minimum ?'],
      ['Если товара не хватит, вам подойдёт меньшее количество или подобрать замену?', 'Сколько штук вам нужно как минимум?']],
    address:['Адрес доставки',
      ['Could you check the delivery address in your Etsy order?', 'Please confirm that the house number and postal code are correct.'],
      ['Könnten Sie die Lieferadresse in Ihrer Etsy-Bestellung prüfen?', 'Bitte bestätigen Sie, dass Hausnummer und Postleitzahl stimmen.'],
      ['Pourriez-vous vérifier l’adresse de livraison de votre commande Etsy ?', 'Merci de confirmer le numéro de rue et le code postal.'],
      ['Проверьте, пожалуйста, адрес доставки в заказе Etsy.', 'Подтвердите, что номер дома и почтовый индекс верны.']],
    details:['Уточнить данные',
      ['Could you confirm your chosen variant and quantity?', 'If you selected a color, please include its name or number.'],
      ['Könnten Sie die gewählte Variante und Menge bestätigen?', 'Bitte nennen Sie gegebenenfalls auch den Farbnamen oder die Farbnummer.'],
      ['Pourriez-vous confirmer la variante et la quantité choisies ?', 'Si vous avez choisi une couleur, merci de préciser son nom ou son numéro.'],
      ['Подтвердите, пожалуйста, выбранный вариант и количество.', 'Если вы выбрали цвет, укажите его название или номер.']],
    delay:['Возможная задержка',
      ['Would a later dispatch work for you?', 'Please let us know if you need your order by a particular date.'],
      ['Wäre ein späterer Versand für Sie in Ordnung?', 'Falls Sie die Bestellung bis zu einem bestimmten Datum benötigen, teilen Sie uns das bitte mit.'],
      ['Un envoi plus tardif vous conviendrait-il ?', 'Merci de nous indiquer si vous avez besoin de votre commande avant une date précise.'],
      ['Подойдёт ли вам более поздняя отправка?', 'Сообщите, если заказ нужен к определённой дате.']],
    split:['Несколько посылок',
      ['Would it be convenient for you to receive your order in separate parcels?', 'The parcels may arrive on different days.'],
      ['Wäre es für Sie in Ordnung, Ihre Bestellung in mehreren Paketen zu erhalten?', 'Die Pakete können an verschiedenen Tagen ankommen.'],
      ['Accepteriez-vous de recevoir votre commande en plusieurs colis ?', 'Les colis pourraient arriver à des dates différentes.'],
      ['Вам удобно получить заказ несколькими посылками?', 'Они могут прийти в разные дни.']],
    delivery:['Проблема доставки',
      ['Has your parcel arrived?', 'If not, please let us know whether you received a collection notice.'],
      ['Ist Ihr Paket angekommen?', 'Falls nicht, haben Sie eine Abholbenachrichtigung erhalten?'],
      ['Avez-vous reçu votre colis ?', 'Sinon, pourriez-vous nous dire si vous avez reçu un avis de passage ?'],
      ['Вы получили посылку?', 'Если ещё нет, подскажите, приходило ли извещение о получении.']],
    reminder:['Напомнить об ответе',
      ['Could you please check our previous message about your order?', 'Your reply will help us agree on the next step.'],
      ['Könnten Sie bitte unsere letzte Nachricht zu Ihrer Bestellung lesen?', 'Ihre Antwort hilft uns, das weitere Vorgehen abzustimmen.'],
      ['Pourriez-vous consulter notre dernier message au sujet de votre commande ?', 'Votre réponse nous aidera à convenir de la suite.'],
      ['Посмотрите, пожалуйста, наше предыдущее сообщение о заказе.', 'Ваш ответ поможет нам согласовать дальнейшие действия.']]
  }
  const languages={
    en:[1,'English','Hello!','Thank you!'],
    de:[2,'Deutsch','Guten Tag!','Vielen Dank!'],
    fr:[3,'Français','Bonjour !','Merci !'],
    ru:[4,'Русский','Здравствуйте!','Спасибо!']
  }
  function templates(draft,text,insert,hint){
    const prefs=draft.picker??={scenario:'details',language:'en',length:'short'}
    const preview=el('p',null,'event')
    const translation=section('Перевод шаблона на русский',preview)
    function compose(lang){
      const [index,,hello,thanks]=languages[lang]
      const [question,detail]=messages[prefs.scenario][index]
      return prefs.length==='short'?hello+' '+question:[hello,question+' '+detail,thanks+'\nHollywool'].join('\n\n')
    }
    function update(){
      translation.hidden=prefs.language==='ru'
      preview.textContent=compose('ru')
    }
    function select(key,label,items){
      const control=el('select')
      control.setAttribute('aria-label',label)
      for(const [id,value] of items)control.add(new Option(value,id))
      control.value=prefs[key]
      control.addEventListener('change',()=>{prefs[key]=control.value;update()})
      return control
    }
    const picker=section('Шаблоны сообщений',
      select('scenario','Ситуация',Object.entries(messages).map(([id,[label]])=>[id,label])),
      select('language','Язык покупателя',Object.entries(languages).map(([id,[,label]])=>[id,label])),
      select('length','Длина сообщения',[['short','Кратко'],['full','Подробно']]),
      translation,button('Вставить шаблон',()=>{
        if(text.value.trim() && text.value!==draft.inserted){
          hint.textContent='Чтобы заменить текст, сначала очистите поле.'
          text.focus()
          return
        }
        draft.inserted=compose(prefs.language)
        insert(draft.inserted)
        hint.textContent='Проверьте текст перед отправкой.'
        picker.open=false
        text.focus()
      }))
    update()
    return picker
  }
  function etsy(box,order,draft,action){
    const history=order.work.events || []
    const latest=kind=>history.slice().reverse().find(e=>e.action===kind)
    const stored=latest('etsy_draft'), sent=latest('etsy_sent')
    const text = field('Напишите сообщение для Etsy',draft.etsy??stored?.text,v=>{draft.etsy=v})
    text.rows = 5
    const hint = el('small','')
    hint.setAttribute('role','status')
    async function copy(){
      if(!text.value.trim()){text.focus();hint.textContent='Сначала введите сообщение.';return}
      try{
        await navigator.clipboard.writeText(text.value)
        hint.textContent='Скопировано. Вставьте текст и отправьте его вручную в Etsy.'
      }catch{
        text.focus()
        text.select()
        hint.textContent='Текст выделен. Выберите «Копировать» в меню устройства.'
      }
    }
    function insert(value){
      if(value.length>1000){hint.textContent='Сократите текст до 1000 символов.';return}
      text.value=value
      draft.etsy=value
    }
    const add = button('Вставить данные заказа',()=>{
      const receipt=String(order.receipt||'')
      const lines = [...(/^\d+$/.test(receipt)?['#'+receipt]:[]),
        ...order.items.filter(i=>i.name).map(i=>i.name+' × '+i.quantity)]
      insert([text.value.trimEnd(),lines.join('\n')].filter(Boolean).join('\n'))
      text.focus()
    })
    const open=button('Открыть Etsy ↗',()=>{
      const url='https://www.etsy.com/messages'
      if(window.Telegram?.WebApp?.openLink)window.Telegram.WebApp.openLink(url)
      else window.open(url,'_blank','noopener,noreferrer')
    })
    const template=templates(draft,text,insert,hint)
    const edit=el('div',null,'options'), mark=el('div',null,'options')
    action('Сохранить черновик','etsy_draft',edit)
    edit.append(button('Скопировать текст',copy),open)
    const confirm=section('Подтвердить отправку',el('small','Подтверждайте только после отправки в Etsy. CRM поставит проверку через сутки или сохранит более ранний срок.'),mark)
    action('Я отправил сообщение в Etsy','etsy_sent',mark)
    const details=section('Сообщение для Etsy',el('small','Сохраните черновик перед выходом. Отправка вручную в Etsy.'),template,text,add,edit,hint,confirm)
    if(stored)details.append(el('small','Сохранено · '+stamp(stored.at)+' · Париж'))
    if(sent)details.append(el('small','Отмечено вручную · '+stamp(sent.at)+' · Париж. Ответ проверяйте в Etsy.'))
    box.append(details)
    return text
  }
  async function catalogPage(params,controller){
    const auth=window.crmSession?'Session '+window.crmSession:'tma '+window.Telegram?.WebApp?.initData
    const timer=setTimeout(()=>controller.abort(),15000)
    try{
      const response=await fetch('/catalog',{
        method:'POST',headers:{Authorization:auth,'Content-Type':'application/json'},
        body:JSON.stringify(params),credentials:'omit',cache:'no-store',redirect:'error',signal:controller.signal
      })
      if(response.status===401||response.status===403)window.crmDenied?.()
      if(!response.ok)throw Error()
      const data=await response.json()
      if(!Array.isArray(data.products)||!Number.isFinite(data.at))throw Error()
      return data
    }finally{clearTimeout(timer)}
  }
  function catalogLookup(qty,select,onClose){
    const picker=el('div',null,'catalog')
    picker.hidden=true
    const results=el('div',null,'catalog-results')
    const status=el('small','')
    status.setAttribute('role','status')
    const query=el('input')
    query.setAttribute('aria-label','Поиск товара по названию')
    query.type='search'
    query.maxLength=100
    query.autocomplete='off'
    query.placeholder='Начните вводить название'
    query.enterKeyHint='search'
    const trail=el('div',null,'catalog-trail')
    let controller,debounce,activeQuery
    function reset(){
      clearTimeout(debounce)
      controller?.abort()
      controller=null
      activeQuery=null
      results.replaceChildren()
      trail.replaceChildren()
      status.textContent=''
    }
    function close(){
      reset()
      picker.hidden=true
      onClose?.()
    }
    async function show(params,path=[],page=1){
      if(page===1)reset()
      if(params.query!==undefined&&params.query.length<2){
        status.textContent='Введите хотя бы два символа.'
        return
      }
      activeQuery=params.query
      const request=controller=new AbortController()
      status.textContent='Ищем в Shopware…'
      try{
        const data=await catalogPage(page===1?params:{...params,page},request)
        if(controller!==request||!picker.isConnected)return
        const categories=data.categories||[]
        if(!Array.isArray(categories))throw Error()
        if(page===1&&params.parent!==undefined){
          if(path.length)trail.append(button('← Выше',()=>browse(path.slice(0,-1))))
          trail.append(el('b',path.map(c=>c.name).join(' / ')||'Разделы каталога'))
        }
        for(const category of categories){
          results.append(button(category.name+' →',()=>browse([...path,category]),'category'))
        }
        for(const product of data.products){
          if(!product.sku||!product.name||product.sku===product.name)continue
          const stock=product.availableStock
          const hint=product.active===false?'Снят с продажи':product.active!==true?'Статус неизвестен':!Number.isInteger(stock)?'Остаток неизвестен':stock<1?'Нет в наличии':'Доступно · '+stock
          const choose=button(product.name,()=>{
            select(product)
            close()
            qty.focus()
          })
          choose.append(el('small',hint))
          choose.disabled=product.active!==true||!Number.isInteger(stock)||stock<1
          results.append(choose)
        }
        if(data.more)results.append(button('Показать ещё',e=>{e.currentTarget.remove();show(params,path,page+1)},'category'))
        status.textContent=!results.childElementCount?'Ничего не найдено.':data.products.length?'Остаток Shopware · '+stamp(data.at)+' · без резерва':''
      }catch{
        if(controller!==request||!picker.isConnected)return
        activeQuery=null
        status.textContent='Каталог временно недоступен.'
        results.append(button('Повторить',e=>{e.currentTarget.remove();show(params,path,page)}))
      }
    }
    function browse(path){
      query.value=''
      show({parent:path.at(-1)?.id??null},path)
    }
    const search=()=>{
      const term=query.value.trim()
      if(term!==activeQuery)show({query:term})
    }
    query.addEventListener('input',e=>{
      reset()
      if(e.isComposing)return
      if(query.value.trim().length>=2)debounce=setTimeout(search,250)
      else status.textContent='Введите от двух букв или откройте каталог.'
    })
    query.addEventListener('keydown',e=>{
      if(e.key==='Enter'&&!e.isComposing){e.preventDefault();search()}
      if(e.key==='Escape')close()
    })
    const controls=el('div',null,'options')
    controls.append(button('Найти',search),button('Каталог',()=>browse([])),button('Закрыть',close))
    picker.append(query,controls,trail,status,results)
    function open(){
      reset()
      picker.hidden=false
      status.textContent='Введите от двух букв или откройте каталог.'
      query.value=''
      query.focus()
    }
    return {picker,open,close}
  }
  function editLines(order,draft,action){
    const saved=order.work.orderDraft
    const box=section(saved?'Черновик состава · '+saved.lines.length:'Изменить состав')
    box.classList.add('line-editor')
    const controls=el('div',null,'options')
    function discard(){
      const target=el('div',null,'options')
      const confirm=button('Удалить черновик',()=>{
        target.replaceChildren()
        action('Да, удалить','order_discard',target)
        target.append(button('Отмена',()=>target.replaceChildren(confirm)))
      })
      target.append(confirm)
      box.append(target)
    }
    const names=draft.productNames??=new Map()
    for(const item of order.items)if(item.name&&item.name!==item.sku)names.set(item.sku,item.name)
    const unresolved=new Map()
    function describe(line,node){
      const sku=line.sku
      node.textContent=names.get(sku)||(sku?'Уточняем название…':'Выбрать товар')
      if(sku&&!names.has(sku)){
        if(!unresolved.has(sku))unresolved.set(sku,[])
        unresolved.get(sku).push({line,node})
      }
    }
    function savedRow(line){
      const row=el('small'), name=el('span')
      describe(line,name)
      row.append(name,' × '+line.quantity)
      box.append(row)
    }
    box.addEventListener('toggle',async()=>{
      if(!box.open||!unresolved.size)return
      const skus=[...unresolved.keys()]
      try{
        const data=await catalogPage({skus},new AbortController())
        for(const p of data.products)if(p.name&&p.name!==p.sku&&!names.has(p.sku))names.set(p.sku,p.name)
      }catch{ /* Keep the saved choice intact if name lookup is unavailable. */ }
      for(const [sku,entries] of unresolved){
        for(const {node,line} of entries)if(line.sku===sku)node.textContent=names.get(sku)||'Название недоступно'
        if(names.has(sku))unresolved.delete(sku)
      }
    })
    // Display enrichment can refresh independently of the order revision.
    const items=order.items.map(({imageUrl,variant,...line})=>line)
    const key=JSON.stringify([order.work.revision,items,saved])
    if(saved?.stale || (draft.lines && draft.lineKey!==key)){
      box.open=true
      box.append(el('p','Заказ изменился. Сверьте черновик с новым составом.','warning'))
      for(const line of draft.lines||saved.lines)savedRow(line)
      if(draft.lines)box.append(button('Сбросить несохранённые правки',()=>{
        delete draft.lines
        box.replaceWith(editLines(order,draft,action))
      }))
      else discard()
      return box
    }
    const blocked=order.work.orderEditAllowed!==true
    const planning=blocked&&!saved&&order.currency==='EUR'&&['Shopware','Etsy'].includes(order.channel)&&!order.stateHold&&order.state!=='cancelled'
    if(blocked&&!planning){
      if(!saved){
        if(!order.items.some(i=>i.supplier&&!i.digital))return null
        box.append(el('p','Изменения заблокированы. Проверьте этап передачи каждого склада. Этикетка не подтверждает отгрузку или отмену заявки.','hint'))
        return box
      }
      box.append(el('p','Заказ уже нельзя редактировать.','warning'))
      for(const line of saved.lines)savedRow(line)
      discard()
      return box
    }
    if(planning)box.append(el('p','Только расчёт. Если заявка уже на складе, сначала получите подтверждение отмены. Отгруженные товары меняйте через возврат.','notice'))
    else box.append(el('small','Черновик CRM. Сохранение не меняет заказ, оплату и резерв. Поставщикам ничего не отправится.'))
    box.append(el('style',`
      .crm-work .line-editor .edit-line{grid-template-columns:minmax(0,1fr) auto;gap:8px;padding:14px 0;margin:0;border-bottom:1px solid var(--line)}
      .line-editor .edit-line .product-choice{grid-column:1/-1;width:100%;font-size:16px;min-height:48px}
      .line-editor .stepper{display:grid;grid-template-columns:44px minmax(0,72px) 44px;gap:4px;align-items:center}
      .crm-work .line-editor .stepper button{font-size:22px;border-radius:10px;background:var(--soft);min-height:44px}
      .line-editor .stepper input{text-align:center;appearance:textfield}
      .line-editor .stepper input::-webkit-inner-spin-button{appearance:none}
      .line-editor .stepper button:disabled{opacity:.42}
      .line-editor .change-summary{font-weight:600;color:var(--accent)}
    `))
    const rows=el('div'), fields=[]
    const changes=draft.lines||saved?.lines||[]
    const summary=el('p',null,'hint')
    const quote=el('div',null,'amendment-quote')
    let generation=0
    function changed(){
      generation++
      quote.replaceChildren()
      draft.lineKey=key
      draft.lines=fields.map(f=>({index:f.index,sku:f.sku,quantity:f.qty.value===''?null:Number(f.qty.value)}))
        .filter(l=>l.index===null||l.sku!==order.items[l.index].sku||l.quantity!==order.items[l.index].quantity)
      summary.textContent='Изменений · '+draft.lines.length
    }
    function add(index,value){
      const original=index===null?null:order.items[index]
      const line=el('div',null,'edit-line')
      const qty=el('input')
      const title=original?(names.get(original.sku)||'Товар')+' × '+original.quantity:'Новый товар'
      const entry={index,sku:value?.sku??original?.sku??'',qty}
      const lookup=catalogLookup(qty,product=>{
        names.set(product.sku,product.name)
        entry.sku=product.sku
        describe(entry,choice)
        sync()
        changed()
      },()=>{
        if(!original&&!entry.sku&&fields.includes(entry)){
          fields.splice(fields.indexOf(entry),1)
          line.remove()
          changed()
        }
      })
      const choice=button('',()=>lookup.picker.hidden?lookup.open():lookup.close(),'product-choice')
      describe(entry,choice)
      qty.type='number'
      qty.inputMode='numeric'
      qty.min=original?'0':'1'
      qty.max='9999'
      qty.value=value?.quantity===null?'':String(value?.quantity??original?.quantity??1)
      qty.setAttribute('aria-label','Количество · '+title)
      fields.push(entry)
      const comparison=el('small','','change-summary')
      comparison.setAttribute('role','status')
      function step(delta){
        const next=qty.valueAsNumber+delta
        if(!Number.isInteger(next)||next<Number(qty.min)||next>Number(qty.max))return
        qty.value=String(next)
        sync()
        changed()
      }
      const less=button('−',()=>step(-1))
      const more=button('+',()=>step(1))
      less.setAttribute('aria-label','Уменьшить количество · '+title)
      more.setAttribute('aria-label','Увеличить количество · '+title)
      const toggle=button('Убрать',()=>{
        if(!original){
          if(!entry.sku){lookup.close();return}
          fields.splice(fields.indexOf(entry),1)
          line.remove()
        }else{
          qty.value=qty.value==='0'?String(original.quantity):'0'
          entry.sku=original.sku
          describe(entry,choice)
          sync()
        }
        changed()
      })
      function sync(){
        const n=qty.valueAsNumber
        const valid=Number.isInteger(n)&&n>=Number(qty.min)&&n<=Number(qty.max)
        less.disabled=!valid||n<=Number(qty.min)
        more.disabled=!valid||n>=Number(qty.max)
        const before=original?.quantity??0
        const difference=n-before
        const label=!entry.sku?'Выберите товар':!valid?'Проверьте количество':
          !original?'Новый товар · '+n+' шт.':n===0?'Убрать все '+before+' шт.':
          entry.sku!==original.sku?'Замена · '+title+' → '+n+' шт. нового товара':
          difference===0?'В заказе '+n+' шт.':
          before+' → '+n+' шт. · '+(difference>0?'добавить ':'убрать ')+Math.abs(difference)+' шт.'
        comparison.textContent=label
        if(!original)return
        const removed=n===0
        choice.disabled=removed
        if(removed){
          lookup.close()
          entry.sku=original.sku
          describe(entry,choice)
        }
        toggle.textContent=removed?'Вернуть':'Убрать'
      }
      sync()
      qty.addEventListener('input',()=>{sync();changed()})
      const source=el('small',original?original.supplier+' · нажмите на товар для замены':title)
      line.append(source,choice,lookup.picker,group('stepper',less,qty,more),toggle,comparison)
      rows.append(line)
      return lookup
    }
    order.items.forEach((item,i)=>{
      if(item.sku&&item.supplier&&!item.digital)add(i,changes.find(c=>c.index===i))
    })
    for(const line of changes)if(line.index===null)add(null,line)
    box.append(rows,button('+ Добавить товар',()=>{const lookup=add(null);changed();lookup.open()}),summary,controls)
    if(saved)box.append(el('small','Черновик сохранён · '+stamp(saved.at)+' · Париж'))
    if(order.currency==='EUR'){
      const calculate=button('Рассчитать разницу',async()=>{
        const lines=draft.lines||saved?.lines||[]
        if(!lines.length){quote.replaceChildren(el('small','Сначала измените состав.'));return}
        const request=++generation
        calculate.disabled=true
        quote.replaceChildren(el('small','Проверяю заказ, цены и остатки…'))
        try{
          const data=await returnPost('/billing',{action:'estimate',number:order.number,revision:order.work.revision,lines})
          if(request!==generation||!box.isConnected)return
          if(data.number!==order.number||data.canCreate!==false)throw Error()
          quote.replaceChildren(el('b','Предварительный расчёт'))
          const description=[]
          for(const line of data.changes){
            const name=line.from&&line.to&&line.from!==line.to?line.from+' → '+line.to:line.from||line.to
            const text=name+' · '+line.before+' → '+line.after+' шт. · '+(line.delta>0?'+':'')+euro(line.delta)
            description.push(text)
            quote.append(el('p',text))
          }
          for(const item of data.stock){
            const enough=Number.isInteger(item.available)&&item.available>=item.needed
            quote.append(el('small',item.name+' · нужно ещё '+item.needed+' · в наличии '+(item.available??'неизвестно'),enough?'hint':'warning'))
          }
          quote.append(el('p','Итого · '+euro(data.original)+' → '+euro(data.revised)))
          if(data.balance===null)quote.append(el('b','Сумма оплаты требует сверки'))
          else{
            const line=data.balance>0?'К доплате · '+euro(data.balance):data.balance<0?'К возврату · '+euro(-data.balance):'Доплата не нужна'
            quote.append(el('p','Оплачено · '+euro(data.paid)+' · возвращено '+euro(data.refunded)),el('b',line))
            description.push(line)
          }
          quote.append(el('p','Цены по заказу и каталогу. Доставка и скидки без пересчёта. Резерв и счёт не созданы.','hint'))
          if(order.channel==='Etsy')quote.append(el('p','Оформите изменения и доплату в Etsy.','notice'))
          const copy=button('Скопировать расчёт',async()=>{
            const text=['№'+(order.receipt||order.number)+' · Предварительный расчёт',...description].join('\n')
            try{await navigator.clipboard.writeText(text);copy.textContent='Скопировано'}
            catch{const field=el('textarea');field.readOnly=true;field.value=text;copy.replaceWith(field);field.select()}
          })
          quote.append(copy)
        }catch(error){
          if(request===generation)quote.replaceChildren(el('p',error.message==='409'?'Заказ изменился или нет точной цены. Обновите карточку.':'Проверьте товары и количество. Расчёт недоступен.','warning'))
        }finally{calculate.disabled=false}
      })
      controls.append(calculate)
      box.append(quote)
    }
    if(!planning)action('Сохранить состав','order_draft',controls,'primary')
    if(saved)discard()
    return box
  }
  function profile(container,order,history,refresh,openOrder){
    mount(container,order,refresh,'',{history,openOrder})
  }
  function mount(container,order,refresh,success='',client=null){
    container.classList.add('crm-work')
    const work = order.work
    container.replaceChildren(el('h2',client?'Предпочтения клиента':'Работа с заказом'))
    if(!work || !Object.hasOwn(states,work.status) || !Number.isInteger(work.version)){
      container.append(el('p','Задачи CRM временно недоступны.','hint'))
      return
    }
    const draft = drafts.get(order.number) || {}
    drafts.set(order.number,draft)
    if(draft.saving){
      container.append(el('p','Сохраняем изменения…','hint'))
      draft.resume=()=>{if(container.isConnected)mount(container,order,refresh,'',client)}
      return
    }
    const panel = el('div',null,'card panel')
    const message = el('p',success,'feedback')
    message.setAttribute('role','status')
    const noteKey=client?'preference':'note'
    const note = field(client?'Что важно клиенту':'Внутренняя заметка',draft[noteKey],v=>{draft[noteKey]=v})
    let etsyText
    note.maxLength = 1000
    const controls = el('div',null,'options')
    const buttons = []
    function action(label,kind,target,cls){
      const b = button(label,()=>save(kind),cls)
      buttons.push(b)
      target.append(b)
    }
    function warn(text){
      message.classList.add('warning')
      message.textContent = text
    }
    const interval = el('select')
    interval.setAttribute('aria-label','Когда проверить')
    for(const [text,seconds] of [['Через час',3600],['Через 4 часа',14400],['Через сутки',86400],['Через 2 дня',172800]]){
      interval.add(new Option(text,String(seconds)))
    }
    async function save(kind){
      if(pending.has(order.number)){warn('Изменение уже сохраняется.');return}
      const data = {number:order.number,version:work.version,revision:work.revision,action:kind}
      if(kind==='order_draft'){
        const lines=draft.lines
        if(!lines?.length){warn('Сначала измените состав.');return}
        if(lines.some(l=>!l.sku||!Number.isInteger(l.quantity)||l.quantity<(l.index===null?1:0)||l.quantity>9999)){
          warn('Выберите товары и проверьте количество.');return
        }
        data.lines=lines
        if(lines.length>50||new TextEncoder().encode(JSON.stringify(data)).length>8192){
          warn('Слишком много изменений для одного черновика.');return
        }
      }
      if(kind==='etsy_sent')data.text=''
      if(kind===noteKey || kind==='etsy_draft'){
        const source=kind==='etsy_draft'?etsyText:note
        data.text = source.value.trim()
        if(!data.text || data.text.length>1000){warn('Введите от 1 до 1000 символов.');source.focus();return}
      }
      if(kind==='wait'||kind==='remind')data.due=now()+Number(interval.value)
      const auth = window.Telegram?.WebApp?.initData
      if(!auth){warn('Откройте CRM из меню Telegram.');return}
      draft.saving=true
      const submitted=draft.lines
      pending.add(order.number)
      buttons.forEach(b=>{b.disabled=true})
      const editor=panel.querySelector('.line-editor')
      if(editor)editor.inert=true
      note.readOnly=true
      message.classList.remove('warning')
      message.textContent='Сохраняем…'
      const controller = new AbortController()
      const timer = setTimeout(()=>controller.abort(),55000)
      let stale=false
      try{
        const response = await fetch('/case',{
          method:'POST',headers:{Authorization:window.crmSession?'Session '+window.crmSession:'tma '+auth,'Content-Type':'application/json'},
          body:JSON.stringify(data),cache:'no-store',credentials:'omit',redirect:'error',signal:controller.signal
        })
        if(response.status===401 || response.status===403){window.crmDenied?.();warn('Сеанс завершён. Откройте CRM заново из меню Telegram.');return}
        if(response.status===409 || response.status===404){
          stale=true
          warn('Задача изменилась. Обновите заказ перед повторным действием.')
          message.append(el('br'),button('Обновить заказ',refresh))
          return
        }
        if(response.status===400&&kind==='order_draft'){
          warn('Проверьте выбор товаров и количество. В заказе должен остаться товар.');return
        }
        if(!response.ok)throw Error()
        const next = (await response.json()).work
        if(!next || !Number.isInteger(next.version) || next.version<=work.version || !Object.hasOwn(states,next.status))throw Error()
        order.work=next
        if(kind==='order_draft'||kind==='order_discard'){
          if(draft.lines===submitted)delete draft.lines
        }
        if(kind===noteKey && note.value.trim()===data.text)draft[noteKey]=''
        if(kind==='etsy_draft' && etsyText.value.trim()===data.text)delete draft.etsy
        draft.saving=false
        pending.delete(order.number)
        if(container.isConnected)mount(container,order,refresh,events[kind],client)
      }catch{
        stale=true
        warn('Сохранение не подтверждено. Проверьте историю задачи перед повтором.')
        message.append(el('br'),button('Обновить заказ',refresh))
      }finally{
        clearTimeout(timer)
        pending.delete(order.number)
        draft.saving=false
        draft.resume?.()
        delete draft.resume
        if(editor)editor.inert=false
        note.readOnly=false
        buttons.forEach(b=>{b.disabled=stale})
      }
    }
    if(client){
      const linked=order.customer.id
      const related=linked?[order,...client.history.filter(o=>o.number!==order.number && o.customer.id===linked)]:[order]
      const entries=related.flatMap(o=>(o.work?.events || []).filter(e=>e.action==='preference').map(e=>({o,e}))).sort((a,b)=>b.e.at-a.at)
      panel.append(el('small',linked?'Заметка доступна в истории клиента.':'Гость · заметка только к заказу №'+order.number),message,note,controls)
      action('Сохранить предпочтение','preference',controls,'primary')
      for(const {o,e} of entries){
        const entry=el('div',null,'event')
        const label='№'+o.number+' · '+stamp(e.at)+' · Париж'
        entry.append(client.openOrder?button(label,()=>client.openOrder(o)):el('small',label),el('p',e.text))
        panel.append(entry)
      }
      container.append(panel)
      return
    }
    if(container.isConnected){
      const notice=document.getElementById('order-reason')
      if(notice)notice.textContent=reason(order)
      document.querySelectorAll('[data-handoff-controls]').forEach(x=>x.hidden=!!work.orderDraft)
    }
    panel.append(el('b',states[work.status]))
    if(work.due && work.status!=='resolved'){
      const late=work.due<=now()
      panel.append(el('small',(late?'Срок прошёл · ':'Проверить · ')+stamp(work.due)+' · Париж',late?'warning':''))
    }
    panel.append(el('small','Действия только в CRM. Заказ в магазине не изменится.'),message,controls)
    const editor=editLines(order,draft,action)
    if(editor){
      editor.classList.add('line-editor')
      if(success===events.order_draft)editor.open=true
      panel.append(editor)
    }
    if(work.status==='resolved')action('Открыть снова','reopen',controls)
    else{
      if(work.status!=='manual')action('Взять в работу','take',controls,'primary')
      if(work.status!=='new'&&!work.orderDraft)action('Закрыть задачу','resolve',controls)
      const timeline=el('div',null,'options')
      action('Напомнить','remind',timeline)
      action('Жду ответа','wait',timeline)
      panel.append(section('Назначить проверку',interval,timeline,el('small','Срок появится в списке задач CRM.')))
    }
    const notes=el('div',null,'options')
    action('Сохранить заметку','note',notes)
    panel.append(note,notes)
    if(order.channel==='Etsy'){
      etsyText=etsy(panel,order,draft,action)
      if(success===events.etsy_draft || success===events.etsy_sent)etsyText.closest('details').open=true
    }
    const history=Array.isArray(work.events)?work.events.slice().sort((a,b)=>b.at-a.at):[]
    if(history.length){
      const log=section('История задачи · '+history.length)
      for(const event of history){
        const entry=el('div',null,'event')
        entry.dataset.eventAt=String(event.at)
        entry.dataset.action=event.action
        entry.dataset.eventIndex=String(work.events.indexOf(event))
        entry.append(el('small',stamp(event.at)+' · '+(events[event.action]||'Изменение')))
        if(event.text)entry.append(el('p',event.text))
        if(event.due)entry.append(el('small','Проверить · '+stamp(event.due)+' · Париж'))
        log.append(entry)
      }
      panel.append(log)
    }
    container.append(panel)
  }

  function claimPanel(o,openAction,detail){
    const c=o.claim
    const box=group('return-ops claim-panel')
    const intent={return:'Возврат товара',address:'Изменение адреса',cancel:'Отмена заказа',refund:'Просит вернуть деньги',exchange:'Обмен',missing:'Не получил заказ',damage:'Повреждение',review:'Нужно уточнить запрос'}
    const states={open:'Расследование продолжается',closed:'Обращение закрыто',conflict:'Противоречивые ответы',review:'Нет однозначной связи с посылкой',unverified:'Не найдено подтверждение в почте',unknown:'Итог пока неизвестен'}
    box.append(el('b','Михалыч · '+(intent[c.intent]||intent.review)))
    if(c.answeredAt)box.append(el('small','Zoho принял ответ из CRM · '+new Date(c.answeredAt*1000).toLocaleString('ru-RU',{timeZone:'Europe/Paris'})+' · Париж'))
    if(c.advice&&!c.stale)box.append(el('p',c.advice,'notice'))
    if(c.learnedStep&&!c.stale&&!c.answeredAt)box.append(el('small','Из похожих обращений · '+c.learnedStep))
    if(c.threadMatch)box.append(el('small','Номер заказа найден в предыдущем письме этой переписки.'))
    box.append(el('small','Предыдущих писем от клиента — '+c.prior))
    box.append(el('p','Sendcloud '+(c.ticket?'№'+c.ticket:'')+' · '+states[c.status]))
    if(c.loss)box.append(el('p','Есть сообщение об утрате'))
    if(c.credit)box.append(el('p','Одобрено магазину '+(c.credit/100).toFixed(2)+' €'+(c.shipping?' + доставка':'')+'. Зачисление не подтверждено.'))
    box.append(el('small','По письмам Zoho · '+new Date(c.checked*1000).toLocaleString('ru-RU')))
    if(c.stale)box.append(el('p','Данные устарели. Ожидается сверка.'))
    const source=group('mail-entry')
    const read=button('Письмо клиента',async()=>{
      read.disabled=true
      source.replaceChildren(el('small','Сверяем переписку…'))
      try{
        const {text,version}=await returnPost('/mail',{action:'claim_read',number:o.number,...(c.caseId?{caseId:c.caseId}:{})})
        if(!box.isConnected)return
        const prompt=field('Что ответить? Можно по-русски.','',()=>{})
        const preview=el('p','','event')
        const draft=button('Подготовить черновик · платно',async()=>{
          if(!prompt.value.trim()){prompt.focus();return}
          draft.disabled=true
          preview.textContent='Готовим черновик…'
          try{
            const reply=await returnPost('/mail',{action:'claim_draft',number:o.number,version,instruction:prompt.value.trim()})
            preview.textContent=reply.text
          }catch{preview.textContent='Обновите письмо. Черновик не готов.'}
          finally{draft.disabled=false}
        })
        source.replaceChildren(el('p',text,'event'))
        if(openAction){
          const actions=group('options')
          if(detail&&c.intent==='refund'&&!c.stale)actions.append(button('Проверить возврат',()=>openAction(true),'primary'))
          actions.append(button('Открыть переписку',()=>openAction(false)))
          source.append(actions)
        }
        source.append(prompt,draft,preview)
      }catch{source.textContent='Не удалось подтвердить последнее письмо. Обновите CRM.'}
      finally{read.disabled=false}
    })
    read.className='claim-read'
    box.append(read,source)
    return box
  }

  const ownerReasons={loss:'Утрата посылки',return:'Возврат товара',damage:'Повреждение',
    exchange:'Обмен',cancellation:'Отмена',goodwill:'Компенсация',other:'Другое'}
  const refundStates={approval:'На согласовании в Stripe',confirmed:'Подтверждён',pending:'В обработке',unknown:'Нужна сверка',failed:'Отклонён'}
  const euro=n=>(n/100).toFixed(2).replace('.',',')+' €'
  const notifiedRefunds=new Set()
  const paymentNames={paypal:'PayPal',stripe:'Stripe'}
  function refundReply(o,refunded,full,provider){
    const language=o.locale?.slice(0,2).toLowerCase()
    const amount=euro(refunded)
    const messages={
      en:'We’re sorry for the inconvenience. We’ve issued a '+(full?'full':'partial')+' refund. The total refunded to your original payment method is €'+(refunded/100).toFixed(2)+'.',
      de:'bitte entschuldigen Sie die Unannehmlichkeiten. Wir haben Ihnen '+(full?'den vollen Betrag':'einen Teilbetrag')+' erstattet. Insgesamt haben wir '+amount+' auf Ihr ursprüngliches Zahlungsmittel zurückgebucht.',
      fr:'Nous vous présentons nos excuses pour ce désagrément. Nous avons effectué un remboursement '+(full?'intégral':'partiel')+'. Le montant total remboursé sur votre moyen de paiement initial est de '+amount+'.',
      ru:'Приносим извинения за неудобства. Мы оформили '+(full?'полный':'частичный')+' возврат. Всего на исходный способ оплаты возвращено '+amount+'.'
    }
    const text=messages[language]
    return {key:JSON.stringify([o.number,provider,refunded]),language,
      text:text?[replies[language][0],text,replies[language][5]].join('\n\n'):'',
      prompt:'Извинись за неудобства. '+paymentNames[provider]+' подтвердил '+(full?'полный':'частичный')+' возврат. Всего возвращено '+amount+'. Не обещай срок зачисления.'}
  }
  function billing(o){
    const number=o.number, lock='billing:'+number
    const box=el('div',null,'panel')
    const panel=section('Ссылка на оплату или счёт',box)
    panel.className='card crm-work return-ops billing'
    const refresh=()=>load('refresh')
    const update=()=>button('Проверить оплату',refresh)
    const labels={open:'Ожидает оплаты',paid:'Оплачено в Stripe',expired:'Срок ссылки истёк',
      void:'Счёт аннулирован',blocked:'Нужна сверка',unknown:'Ожидаем подтверждение',
      unavailable:'Выставление счёта недоступно',ready:'К оплате'}
    function render(data){
      const {amountCents:amount,state,kind,url}=data
      if(data.number!==number||!Object.hasOwn(labels,state))throw Error()
      const valid=Number.isSafeInteger(amount)&&amount>0
      const title=state==='paid'&&kind==='invoice'?'Счёт отмечен оплаченным':labels[state]
      box.replaceChildren(el('b',title+(valid?' · '+euro(amount):'')))
      if(data.message)box.append(el('small',data.message))
      if(state==='ready'&&data.canCreate===true&&valid){
        function confirm(kind){
          const title=kind==='invoice'?'Выставить счёт':'Создать ссылку'
          box.replaceChildren(el('b','Заказ №'+number+' · '+euro(amount)),
            el('p','Клиенту ничего не отправится автоматически.'),
            button(title+' на '+euro(amount),()=>load(kind,amount,data.revision),'primary'),
            button('Назад',()=>render(data)))
        }
        box.append(group('options',button('Ссылка на оплату',()=>confirm('checkout')),
          button('Выставить счёт',()=>confirm('invoice'))))
        return
      }
      if(state==='open'&&valid&&url){
        const link=new URL(url)
        const host=kind==='invoice'?'invoice.stripe.com':kind==='checkout'?'checkout.stripe.com':''
        if(!host||link.origin!=='https://'+host||link.username||link.password)throw Error()
        const copy=button('Скопировать ссылку',async()=>{
          try{await navigator.clipboard.writeText(url);copy.textContent='Ссылка скопирована'}
          catch{
            const field=el('textarea')
            field.readOnly=true
            field.value=url
            field.setAttribute('aria-label','Ссылка для клиента')
            copy.replaceWith(field)
            field.select()
          }
        },'primary')
        const view=el('a',kind==='invoice'?'Открыть счёт':'Открыть оплату')
        view.href=link.href
        view.target='_blank'
        view.rel='noopener noreferrer'
        view.referrerPolicy='no-referrer'
        box.append(copy,group('options',view,update()))
      }else if(state==='unknown'){
        const stripe=el('a','Открыть Stripe для сверки')
        stripe.href=kind==='invoice'?'https://dashboard.stripe.com/invoices':'https://dashboard.stripe.com/payments'
        stripe.target='_blank'
        stripe.rel='noopener noreferrer'
        box.append(el('small','Заказ №'+number),stripe)
      }else if(state==='open')box.append(update())
    }
    async function load(action,confirmCents,revision){
      if(pending.has(lock))return
      pending.add(lock)
      box.replaceChildren(el('small',confirmCents?'Создаём в Stripe…':'Проверяем заказ…'))
      try{render(await returnPost('/billing',{action,number,confirmCents,revision}))}
      catch{box.replaceChildren(el('p','Статус не подтверждён. Проверьте оплату, прежде чем создавать новый счёт.'),update())}
      finally{pending.delete(lock)}
    }
    panel.addEventListener('toggle',()=>{if(panel.open)load('status')})
    return panel
  }
  function ownerRefund(o,linked=null){
    const number=o.number, key='owner-refund:'+number
    const box=el('div')
    const refresh=button('Обновить платёж',()=>preview())
    const panel=section('Возврат денег',box,group('options',refresh))
    panel.className='card crm-work return-ops owner-refund'
    panel.addEventListener('toggle',()=>{if(panel.open)preview()})

    function approvalNotice(amount){
      const link=el('a','Открыть согласования Stripe','primary')
      link.href='https://dashboard.stripe.com/settings/approvals/requests'
      link.target='_blank'
      link.rel='noopener noreferrer'
      link.onclick=e=>{
        if(window.Telegram?.WebApp?.openLink){e.preventDefault();window.Telegram.WebApp.openLink(link.href)}
      }
      box.append(el('b','№'+number+' · '+euro(amount)),
        el('p','Запрос передан в Stripe. Проверьте сумму и решение в Stripe. Повторно оформлять возврат не нужно.'),
        link,el('small','После решения обновите платёж. Подтверждение выплаты появится по квитанции.'))
    }
    function show(data,completed){
      const {provider,currency,paid,remaining,refunded,history,canRefund,token}=data
      box.replaceChildren()
      if(!Object.hasOwn(paymentNames,provider)||currency!=='EUR'||(data.sandbox!==undefined&&data.sandbox!==false)||
        (linked&&linked.provider!==provider)||(completed&&completed.provider!==provider)||
        ![paid,remaining,refunded].every(n=>Number.isSafeInteger(n)&&n>=0)||!paid||
        remaining+refunded>paid||!Array.isArray(history)){
        box.append(el('small',data.reason||'Не удалось подтвердить платёж. Возврат недоступен.'))
        return
      }
      const name=paymentNames[provider]
      box.append(el('small',name+' · оплачено '+euro(paid)+' · возвращено '+euro(refunded)),
        el('b','Остаток · '+euro(remaining)))
      if(data.reason)box.append(el('small',data.reason))
      if(history.length){
        const log=section('История возвратов · '+history.length)
        for(const h of history){
          const reason=h.reason==='external'?'Вне CRM':lookup(ownerReasons,h.reason)
          const value=Number.isSafeInteger(h.amount)?euro(h.amount):'Нет суммы'
          log.append(el('p',value+' · '+reason+' · '+lookup(refundStates,h.state)),
            el('small',[h.at?stamp(h.at):null,h.reference].filter(Boolean).join(' · ')))
        }
        box.append(log)
      }
      const approval=history.find(h=>h.state==='approval')
      if(provider==='stripe'&&approval){
        approvalNotice(approval.amount)
        return
      }
      if(history.some(h=>!['confirmed','failed'].includes(h.state))||remaining+refunded!==paid){
        box.append(el('p','Есть неподтверждённые операции. Сначала сверьте платёж.','notice'))
        return
      }
      const confirmed=history.filter(h=>h.state==='confirmed')
      if(!confirmed.every(h=>Number.isSafeInteger(h.amount)&&h.amount>0&&typeof h.reference==='string'&&h.reference.trim())||
        new Set(confirmed.map(h=>h.reference)).size!==confirmed.length||
        confirmed.reduce((sum,h)=>sum+h.amount,0)!==refunded){
        box.append(el('small','История возвратов не совпадает с платежом. Обновите платёж.'))
        return
      }
      if(completed&&!confirmed.some(h=>h.reference&&h.reference===completed.reference&&h.amount===completed.amount)){
        box.append(el('small','Ожидаем сверки возврата. Обновите платёж.'))
        return
      }
      if(completed)box.prepend(el('p',name+' подтвердил возврат '+euro(completed.amount)+'.','feedback'))
      if(refunded>0&&!o.receipt&&!o.etsyCheck){
        const reply=refundReply(o,refunded,!remaining,provider)
        const open=button('Написать о возврате',()=>{
          if(!open.isConnected||pending.has('mail:'+number))return
          const chat=mail(number,null,false,reply)
          open.replaceWith(chat)
        },'primary')
        if(notifiedRefunds.has(reply.key))box.append(el('small','Zoho принял уведомление о возврате.'))
        else{
          box.append(open)
          if(completed)open.click()
        }
      }
      if(!remaining)return
      const attempt=JSON.stringify([key,token])
      if(canRefund!==true||typeof token!=='string'||!token.trim()||attemptedRefunds.has(attempt)){
        box.append(el('small','Возврат недоступен. Сначала сверьте платёж.'))
        return
      }
      const stage=group('')
      box.append(stage)
      const mode=select('Способ расчёта',{full:'Весь остаток',amount:'Сумма в евро',percent:'Процент от оплаты'})
      const reason=select('Причина возврата',{'':'Выберите причину',...ownerReasons})
      if(o.claim?.credit>0)reason.value='loss'
      const input=el('input')
      input.inputMode='decimal'
      input.autocomplete='off'
      if(linked){
        mode.value='amount'
        if(Number.isSafeInteger(linked.proposed)&&linked.proposed>0){
          stage.append(el('small','По заявке · '+euro(linked.proposed)))
          if(!refunded&&linked.proposed<=remaining)input.value=(linked.proposed/100).toFixed(2).replace('.',',')
        }
      }
      const hint=el('small')
      const review=button('Проверить возврат',reviewRequest,'primary')
      const edit=group('',mode,input,hint,reason,group('options',review))
      stage.append(edit)
      function value(){
        if(mode.value==='full')return remaining
        const parts=input.value.trim().match(/^(\d+)(?:[.,](\d{1,2}))?$/)
        if(!parts)return null
        const units=Number(parts[1])*100+Number((parts[2]||'').padEnd(2,'0'))
        if(!Number.isSafeInteger(units))return null
        if(mode.value==='amount')return units
        if(units>10000||!Number.isSafeInteger(paid*units))return null
        return Math.round(paid*units/10000)
      }
      function update(){
        const amount=value()
        const valid=amount>0&&amount<=remaining
        const percent=mode.value==='percent'
        input.hidden=mode.value==='full'
        input.placeholder=percent?'Процент от оплаты':'Сумма возврата в евро'
        input.setAttribute('aria-label',input.placeholder)
        hint.textContent=valid?(percent?'От '+euro(paid)+' · ':'')+'К возврату '+euro(amount):
          'Укажите сумму от 0,01 € до '+euro(remaining)+'.'
        review.disabled=!valid||!Object.hasOwn(ownerReasons,reason.value)
      }
      mode.onchange=()=>{input.value='';update()}
      input.oninput=reason.onchange=update
      update()
      async function reviewRequest(){
        update()
        if(review.disabled||!review.isConnected)return
        const amount=value(), why=reason.value
        review.disabled=refresh.disabled=mode.disabled=input.disabled=reason.disabled=true
        let bound
        try{
          bound=await returnPost('/mail',{action:'refund_review',number,token,amount,currency:'EUR',reason:why})
          if(!bound?.token)throw Error()
        }catch{
          box.replaceChildren(el('small','Обновите платёж и проверьте сумму ещё раз.'))
          return
        }finally{refresh.disabled=false}
        if(!review.isConnected)return
        const label='№'+number+' · '+euro(amount)
        const repeat=history.some(h=>h.state!=='failed'&&h.amount===amount&&h.reason===why)
        const confirm=button('Подтверждаю возврат '+label,async()=>{
          if(!confirm.isConnected||confirm.disabled||!panel.open||pending.has(key)||attemptedRefunds.has(attempt))return
          attemptedRefunds.add(attempt)
          pending.add(key)
          confirm.disabled=refresh.disabled=true
          box.replaceChildren(el('small','Проверяем результат…'))
          let result
          try{
            result=await returnPost('/mail',{action:'owner_refund',number,token:bound.token,amount,currency:'EUR',reason:why,confirm:true})
          }catch{result={state:'unknown'}}
          finally{pending.delete(key);refresh.disabled=false}
          if(!panel.isConnected)return
          if(provider==='stripe'&&result?.state==='approval'){
            box.replaceChildren()
            approvalNotice(amount)
          }else if(result?.state==='confirmed'){
            await preview({reference:result.reference,amount,provider})
          }else{
            box.replaceChildren(el('p',result?.state==='pending'?'Возврат в обработке.':'Нет подтверждения возврата.','notice'),
              el('small','Не повторяйте операцию. Обновите платёж для сверки.'))
          }
        },'primary')
        stage.replaceChildren(el('b',name+' · '+label),el('p',ownerReasons[why]),
          el('small',provider==='stripe'?'Проверьте сумму. При запросе Stripe подтвердите возврат отдельно. Письмо не отправится.':'Деньги уйдут клиенту. Отменить операцию нельзя. Письмо не отправится.'))
        if(repeat){
          const ack=el('input')
          ack.type='checkbox'
          confirm.disabled=true
          ack.onchange=()=>{confirm.disabled=!ack.checked}
          const warning=el('label',null,'notice')
          warning.append(ack,'Такая сумма по той же причине уже возвращалась. Нужен ещё один возврат.')
          stage.append(warning)
        }
        stage.append(group('options',button('Изменить',()=>preview()),confirm))
      }
    }
    async function preview(completed=null){
      if(refresh.disabled||pending.has(key))return
      refresh.disabled=true
      box.replaceChildren(el('small','Сверяем платёж…'))
      try{
        const data=await returnPost('/mail',{action:'refund_preview',number})
        if(panel.isConnected)show(data,completed)
      }catch{box.replaceChildren(el('small','Платёж не удалось сверить. Не повторяйте возврат.'))}
      finally{refresh.disabled=false}
    }
    return panel
  }
  function inbox(container,orders,openOrder){
    container.classList.add('crm-work')
    container.replaceChildren()
    const reports=orders.filter(o=>o.claim).sort((a,b)=>b.claim.received-a.claim.received)
    const intents={refund:'Запрос возврата',return:'Возврат товара',address:'Изменение адреса',cancel:'Отмена заказа',exchange:'Обмен',missing:'Не получил заказ',damage:'Повреждение'}
    const excerpt=text=>String(text||'').replace(/\s+/g,' ').trim().slice(0,145)
    function incoming(order,ref,title,meta,preview,urgent){
      const entry=button('',()=>openOrder(order,ref),'row inbox-entry')
      const copy=el('span')
      copy.append(el('b','№'+order.number+' · '+title),el('small',meta,urgent?'urgent':''))
      if(preview)copy.append(el('small',excerpt(preview),'inbox-preview'))
      entry.append(copy,el('i','›'))
      return entry
    }
    if(reports.length){
      const group=el('div',null,'card')
      container.append(el('h2','Обращения · '+reports.length),group)
      for(const o of reports){
        const c=o.claim
        const urgent=!c.stale&&(['cancel','address'].includes(c.intent)||c.status==='conflict')
        const priority=c.stale?'Нужна сверка':urgent?'Приоритет · проверить сейчас':'Обычный приоритет'
        const when=c.received?stamp(c.received/1000)+' · Париж':'Дата неизвестна'
        const summary=c.stale?'Данные могли измениться. Сначала обновите CRM.':c.advice||(
          c.threadMatch?'Связано по предыдущему письму':c.ticket?'Sendcloud №'+c.ticket:'Открыть обращение клиента')
        group.append(incoming(o,{section:'claim',caseId:c.caseId},intents[c.intent]||'Письмо клиента',
          [o.customer?.name,when,priority].filter(Boolean).join(' · '),summary,urgent))
      }
    }
    const active=orders.filter(o=>o.work && (o.work.status==='manual'||o.work.status==='waiting'||(o.work.status==='new'&&o.work.due)))
    if(!active.length){
      const unavailable=orders.some(o=>!o.work)
      container.append(el('p',unavailable?'Не все задачи загружены. Обновите CRM.':'Открытых ручных задач нет.','hint'))
      return
    }
    active.sort((a,b)=>(a.work.due??Infinity)-(b.work.due??Infinity))
    const time=now()
    const groups=[
      ['Срок наступил',active.filter(o=>o.work.due && o.work.due<=time)],
      ['В работе',active.filter(o=>!o.work.due)],
      ['Запланировано',active.filter(o=>o.work.due>time)]
    ]
    for(const [title,entries] of groups){
      if(!entries.length)continue
      const list=el('div',null,'card')
      container.append(el('h2',title+' · '+entries.length),list)
      for(const order of entries){
        const w=order.work
        const recent=(w.events||[]).slice().sort((a,b)=>b.at-a.at)[0]
        const due=w.due&&w.due<=time
        const when=w.due?'Срок '+stamp(w.due):recent?.at?stamp(recent.at):''
        const meta=[states[w.status],when&&when+' · Париж',due?'Срок наступил':''].filter(Boolean).join(' · ')
        list.append(incoming(order,{section:'tasks'},order.customer?.name||'Задача',meta,
          recent?.text||events[recent?.action]||'Открыть задачу',due))
      }
    }
  }
  async function mark(order,supplier,mark,refresh){
    if(pending.has(order.number)||!order.work)throw Error()
    const {version,revision}=order.work
    pending.add(order.number)
    const controller=new AbortController()
    const timer=setTimeout(()=>controller.abort(),55000)
    try{
      const response=await fetch('/case',{
        method:'POST',headers:{Authorization:window.crmSession?'Session '+window.crmSession:'tma '+window.Telegram?.WebApp?.initData,'Content-Type':'application/json'},
        body:JSON.stringify({number:order.number,version,revision,action:'handoff',supplier,mark}),
        cache:'no-store',credentials:'omit',redirect:'error',signal:controller.signal
      })
      if(response.status===401||response.status===403)window.crmDenied?.()
      if(!response.ok||(await response.json()).work.version!==version+1)throw Error()
    }finally{
      clearTimeout(timer)
      pending.delete(order.number)
    }
    await refresh()
  }
  // Customer requests come from Shopware. Inventory and routing are local CRM actions.
  const destinations={home:'Домашний склад · Франция',fulfillment:'Фулфилмент',unassigned:'Место не выбрано',external:'Внешний склад'}
  const grades={new:'Новый',opened:'Вскрытая упаковка',damaged:'Есть повреждения'}
  const inventoryStates={available:'Доступен',reserved:'В резерве',sold:'Продан',transit:'В пути',quarantine:'На проверке'}
  const requestStates={submitted:'Новая заявка',address_sent:'Адрес отправлен',received:'Получено',closed:'Закрыто',rejected:'Отклонено'}
  const warehouseNames={plus_h:'plus H',selected_yarns:'Selected Yarns',unknown:'Требует сверки',digital:'Цифровой товар'}
  const returnReasons={return_unwanted:'Не подошло или не нужно',defect:'Дефект',transport_damage:'Повреждение при доставке',wrong_item:'Не тот товар',other:'Другое'}
  function requestDate(value){
    const parts=typeof value==='string'&&value.match(/^(\d{4})-(\d{2})-(\d{2})/)
    return parts?[parts[3],parts[2],parts[1]].join('.'):''
  }
  const returnTypes={return:'Возврат',exchange:'Обмен',withdrawal:'Отказ от покупки'}
  const lookup=(options,key)=>Object.hasOwn(options,key)?options[key]:'Неизвестно'
  function group(cls,...children){
    const box=el('div',null,cls)
    box.append(...children)
    return box
  }
  function select(label, options){
    const field=el('select')
    field.setAttribute('aria-label',label)
    for(const [key,value] of Object.entries(options))field.add(new Option(value,key))
    return field
  }
  // Chat may only read scoped messages or submit these internal CRM commands.
  async function chatLetter(number,caseId){
    if(!/^\d{3,18}$/.test(number))throw Error()
    if(caseId){
      const letter=await returnPost('/mail',{action:'claim_read',number,caseId})
      if(!letter.text?.trim())throw Error()
      return {text:letter.text,source:'Обращение клиента'}
    }
    const data=await returnPost('/mail',{action:'list',number})
    const candidates=data.messages.filter(m=>m.incoming&&m.thread&&m.canReply)
    if(data.more||candidates.length!==1)throw Error()
    const m=candidates[0]
    const letter=await returnPost('/mail',{action:'read',number,id:m.id})
    if(!letter.text?.trim())throw Error()
    return {text:letter.text,source:'Письмо клиента · '+stamp(Number(m.at)/1000)}
  }
  async function chatTask(number,work,kind,value){
    if(!Number.isSafeInteger(work.version)||!work.revision||pending.has(number))throw Error()
    const data={number,version:work.version,revision:work.revision,action:kind}
    if(kind==='note'&&value?.trim()&&value.length<=240)data.text=value.trim()
    else if(['wait','remind'].includes(kind)&&[3600,14400,86400,172800].includes(value))data.due=now()+value
    else if(!['take','resolve','reopen'].includes(kind))throw Error()
    pending.add(number)
    try{
      const response=await returnPost('/case',data)
      if(!Number.isSafeInteger(response.work?.version)||response.work.version!==work.version+1||
         !Object.hasOwn(states,response.work.status))throw Error()
      return response.work
    }finally{pending.delete(number)}
  }
  async function returnPost(path,payload){
    const abort=new AbortController()
    const timer=setTimeout(()=>abort.abort(),path==="/operator"&&payload.analysis===true?67000:35000)
    try{
      const auth=window.crmSession?'Session '+window.crmSession:'tma '+window.Telegram?.WebApp?.initData
      const response=await fetch(path,{method:'POST',headers:{Authorization:auth,'Content-Type':'application/json'},
        body:JSON.stringify(payload),cache:'no-store',credentials:'omit',redirect:'error',signal:abort.signal})
      if(response.status===401||response.status===403)window.crmDenied?.()
      if(!response.ok)throw Error(String(response.status))
      const data=await response.json()
      if(path==='/operator'||path==='/case'||path==='/order-state'||path==='/activity-read'||path==='/club-balance'||path==='/return-ops'||path==='/pnl'||path==='/billing')return data
      if(path==='/return-suggestion'){
        return typeof data?.text==='string'&&data.text.trim()?data:{}
      }
      if(path==='/return-draft'||path==='/mail-draft'||path==='/assistant-chat'){
        if(!data||typeof data.text!=='string'||!data.text.trim())throw Error()
      }else if(path==='/mail'){
        if(payload.action==='list'&&(!Array.isArray(data?.messages)||typeof data.recipient!=='string'))throw Error()
        if(payload.action==='read'&&typeof data?.text!=='string')throw Error()
      }else if(!Array.isArray(data?.returns)||!Array.isArray(data.stock))throw Error()
      return data
    }finally{clearTimeout(timer)}
  }

  function pnl(number,{preview=false}={}){
    const box=el('div')
    // Keep a stable disclosure position when the order view restores expanded sections.
    const log=section('История изменений')
    log.hidden=true
    const panel=section('Финансовый результат',box,log)
    panel.className='card order-pnl'
    const title=panel.querySelector('summary')
    function caption(label,value){
      if(!preview){title.textContent=label+' · '+value;return}
      title.replaceChildren(el('span',label),el('b',value))
    }
    if(preview)caption('Баланс','Сверяем…')
    const format=new Intl.NumberFormat('ru-RU',{style:'currency',currency:'EUR',signDisplay:'exceptZero'})
    const texts=list=>Array.isArray(list)&&list.every(v=>typeof v==='string'&&v.trim())
    const money=n=>{
      if(!Number.isSafeInteger(n))throw Error()
      return format.format(n/100)
    }
    function line(label,amount,meta){
      const name=el('span',label)
      if(meta)name.append(el('small',meta))
      return group('pair',name,el('b',money(amount)))
    }
    function render(data){
      const {balance,currency,missing,pending,entries,history}=data
      if(currency!=='EUR'||!texts(missing)||!texts(pending)||
        !Array.isArray(entries)||!Array.isArray(history))throw Error()
      const partial=missing.length||pending.length
      const content=document.createDocumentFragment()
      const value=money(balance)
      content.append(el('small','Поступления и расходы с НДС. Чистая прибыль здесь не рассчитана.'))
      if(!entries.length)content.append(el('p','Подтверждённых сумм пока нет.','hint'))
      if(missing.length)content.append(el('p','Не хватает данных · '+missing.join(' · '),'notice'))
      if(pending.length)content.append(el('p','Ожидаем подтверждения · '+pending.join(' · '),'hint'))
      for(const entry of entries){
        if(!texts([entry.label,entry.source]))throw Error()
        const date=/^\d{4}-\d{2}-\d{2}$/.test(entry.date)?entry.date.split('-').reverse().join('.'):'Дата неизвестна'
        content.append(line(entry.label,entry.amount,entry.source+' · '+date))
      }
      if(history.length){
        log.replaceChildren(el('summary','История изменений · '+history.length))
        for(const h of history){
          if(!Number.isSafeInteger(h.at)||!texts(h.missing)||!texts(h.changes))throw Error()
          log.append(line(stamp(h.at),h.balance,h.changes.join(' · ')))
          if(h.missing.length)log.append(el('small','Не учтено · '+h.missing.join(' · ')))
        }
        content.append(log)
      }
      box.replaceChildren(content)
      log.hidden=!history.length
      if(entries.length)caption(partial?'По известным суммам':'Баланс',value)
      else caption('Баланс','Ждём данные')
    }
    let loading=false,loaded=false
    async function read(){
      if(loading||loaded||(!panel.open&&!preview))return
      loading=true
      box.replaceChildren(el('small','Сверяем суммы…'))
      try{
        const data=await returnPost('/pnl',{number})
        if(!panel.isConnected)return
        render(data)
        loaded=true
      }catch(error){
        if(!panel.isConnected)return
        if(preview)caption('Баланс','Повторить')
        box.replaceChildren(el('small','Финансовые данные недоступны.'))
        if(!['401','403'].includes(error.message))box.append(button('Повторить',read))
      }finally{loading=false}
    }
    panel.addEventListener('toggle',read)
    if(preview)queueMicrotask(()=>{if(panel.isConnected)read()})
    return panel
  }

  // Keep drafts in this authenticated window only, scoped to the exact recipient and thread.
  const replies={
    en:['Hello,','Thank you for your message. We’ll check your order and get back to you.','Could you please confirm the delivery address, including the postal code?','Would you like us to suggest an alternative colour or a similar item? You can also proceed with your return.','Could you send us a photo of the issue and the packaging? This will help us look into it.','Kind regards,\nThe Hollywool team'],
    de:['Guten Tag,','vielen Dank für Ihre Nachricht. Wir prüfen Ihre Bestellung und melden uns bei Ihnen.','könnten Sie bitte die Lieferadresse einschließlich der Postleitzahl bestätigen?','dürfen wir Ihnen eine andere Farbe oder einen ähnlichen Artikel vorschlagen? Eine Rückgabe ist selbstverständlich weiterhin möglich.','könnten Sie uns bitte Fotos des Problems und der Verpackung schicken? Das hilft uns bei der Prüfung.','Freundliche Grüße\nIhr Hollywool-Team'],
    fr:['Bonjour,','Merci pour votre message. Nous allons vérifier votre commande et revenir vers vous.','Pourriez-vous confirmer votre adresse de livraison, y compris le code postal ?','Souhaitez-vous une autre couleur ou un article similaire ? Vous pouvez aussi maintenir votre demande de retour.','Pourriez-vous nous envoyer des photos du problème et de l’emballage pour nous aider à examiner votre demande ?','Bien cordialement,\nL’équipe Hollywool'],
    ru:['Здравствуйте!','Спасибо за сообщение. Проверим заказ и вернёмся к вам с ответом.','Подтвердите, пожалуйста, адрес доставки вместе с индексом.','Хотите, чтобы мы подобрали другой цвет или похожий товар? Вы также можете продолжить возврат.','Пришлите, пожалуйста, фотографии повреждения и упаковки. Это поможет нам разобраться.','С уважением,\nКоманда Hollywool']
  }
  const mailLanguages={en:'English',de:'Deutsch',fr:'Français',ru:'Русский',it:'Italiano',es:'Español',fi:'Suomi'}
  // A local hint for the operator. Never send message bodies for language detection.
  function mailLanguage(message,locale){
    const words=new Set((message?.summary||'').toLowerCase().match(/[a-zà-ÿа-яё]+/gu)||[])
    const clues={de:'hallo danke guten bitte meine bestellung ich sie möchte können',
      fr:'bonjour merci votre je commande voudrais vous numéro pouvez bonsoir',
      en:'hello thanks thank please could would my order you what',
      it:'buongiorno salve grazie ordine vorrei potete cortesemente',
      es:'hola gracias pedido quiero podrían quisiera pueden',
      fi:'hei kiitos tilaus haluaisin voisitteko tilaukseni',
      ru:'здравствуйте добрый спасибо мой заказ пожалуйста мне можно хочу адрес'}
    const matches=Object.entries(clues).filter(([,terms])=>terms.split(' ').filter(t=>words.has(t)).length>=2)
    if(matches.length===1)return {value:matches[0][0],source:'По тексту письма'}
    const value=locale?.slice(0,2).toLowerCase()
    return Object.hasOwn(mailLanguages,value)?{value,source:'По языку заказа'}:{value:'en',source:'Уточните язык клиента'}
  }
  function translationControl(number,draft,input,lang,generate,review,update,sourceContext){
    lang.setAttribute('aria-label','Перевести на язык')
    const hint=el('small',draft.languageSource)
    const translation=group('reply-preview')
    translation.setAttribute('role','status')
    const translate=button('Перевести · платно',async()=>{
      const source=input.value
      const instruction='Переведи только следующий текст письма. Сохрани суммы, даты, числа и смысл. Без дополнений и комментариев.\n'+source.trim()
      const key='ai-mail:'+number
      if(!source.trim()||pending.has(key)||pending.has('mail:'+number))return
      if([...instruction].length>1200){
        translation.replaceChildren(el('small','Текст слишком длинный для перевода. Сократите его до 1 090 символов.'))
        return
      }
      pending.add(key)
      review.disabled=translate.disabled=lang.disabled=generate.disabled=true
      translation.replaceChildren(el('small','Михалыч переводит письмо…'))
      try{
        const data=await returnPost('/mail-draft',{number,language:lang.value,instruction,...(sourceContext.channel?sourceContext:{})})
        if(!input.isConnected||source!==input.value)return
        const apply=button('Принять перевод',()=>{
          if(source!==input.value||!apply.isConnected)return
          input.value=data.text
          input.dispatchEvent(new Event('input'))
          input.focus()
        })
        review.disabled=true
        translation.replaceChildren(el('small',data.cached?'Перевод из кэша':'Проверьте перевод'),
          el('p',data.text,'event'),group('options',apply,button('Оставить оригинал',resetTranslation)))
        translation.scrollIntoView({block:'nearest'})
      }catch{
        translation.replaceChildren(el('small','Перевод недоступен. Исходный текст сохранён.'))
      }finally{
        pending.delete(key)
        lang.disabled=generate.disabled=false
        translate.disabled=!input.value.trim()
        if(!translation.querySelector('button'))update()
      }
    })
    translate.disabled=!input.value.trim()
    function resetTranslation(){
      translation.replaceChildren()
      update()
      translate.disabled=lang.disabled||!input.value.trim()
    }
    input.addEventListener('input',resetTranslation)
    lang.addEventListener('change',()=>{
      hint.textContent='Ваш выбор'
      resetTranslation()
    })
    const control=group('translation',group('mail-translate',lang,translate),hint,translation)
    control.append(el('small','ИИ получит ваш текст и статусы заказа. Проверьте личные данные.'))
    return control
  }
  function writingTools(number,draft,input,enabled,context,extras,refund,review,update,order,sourceContext){
    let translation
    const unified=Boolean(extras)
    const lang=select('Язык письма',mailLanguages)
    lang.value=draft.language||'en'
    lang.onchange=()=>{draft.language=lang.value;draft.languageSource='Ваш выбор';preview.replaceChildren()}
    const preview=group('reply-preview')
    const choices=group('options')
    function suggest(text){
      const original=input.value
      input.addEventListener('input',()=>preview.replaceChildren(),{once:true})
      const insert=button(input.value.trim()?'Заменить текст':'Вставить в письмо',()=>{
        if(!insert.isConnected||input.value!==original)return
        input.value=text
        input.dispatchEvent(new Event('input'))
        preview.replaceChildren()
        input.focus()
      })
      preview.replaceChildren(el('p',text,'event'),group('options',insert,button('Отмена',()=>preview.replaceChildren())))
    }
    ;['Проверим заказ','Уточнить адрес','Предложить обмен','Запросить фото'].forEach((label,i)=>{
      choices.append(button(label,()=>{
        const t=replies[lang.value]
        suggest([t[0],t[i+1],t[5]].join('\n\n'))
      }))
    })
    const tools=group('reply-tools',lang,choices)
    const initial={
      en:['We have received your return request. We will confirm the return address in a separate message.','Please send the return to the following address and enclose your order number:'],
      de:['Wir haben Ihre Rückgabeanfrage erhalten. Die Rücksendeadresse teilen wir Ihnen in einer separaten Nachricht mit.','Bitte legen Sie die Bestellnummer bei und senden Sie die Ware an folgende Adresse:'],
      fr:['Nous avons reçu votre demande de retour. Nous vous communiquerons l’adresse de retour dans un prochain message.','Merci de joindre votre numéro de commande et de renvoyer les articles à cette adresse :'],
      ru:['Мы получили вашу заявку на возврат. Адрес для отправки сообщим отдельно.','Пожалуйста, вложите номер заказа и отправьте товар по следующему адресу.']
    }
    const address=field('Проверенный адрес возврата',draft.address,v=>{draft.address=v})
    const withAddress=section('Указать адрес возврата',address,group('options',button('Подготовить письмо с адресом',()=>{
      if(!address.value.trim()){address.focus();return}
      const t=replies[lang.value]
      suggest([t[0],initial[lang.value][1],address.value.trim(),t[5]].join('\n\n'))
    })))
    choices.prepend(button('Заявка получена',()=>{
      const t=replies[lang.value]
      suggest([t[0],initial[lang.value][0],t[5]].join('\n\n'))
    }))
    function updateTemplates(){
      const available=Object.hasOwn(replies,lang.value)
      choices.hidden=withAddress.hidden=!available
      for(const btn of [...choices.querySelectorAll('button'),...withAddress.querySelectorAll('button')])btn.disabled=!available
    }
    lang.addEventListener('change',updateTemplates)
    updateTemplates()
    tools.append(withAddress)
    if(unified){
      extras.append(lang,choices,withAddress)
    }
    if(enabled){
      const first=Boolean(context?.first)
      const language=select('Язык ответа',mailLanguages)
      language.value=draft.replyLanguage||'en'
      language.onchange=()=>{draft.replyLanguage=language.value}
      const prompt=field(context?'Что ответить? Можно по-русски.':'Что сообщить клиенту? Без личных данных.',draft.prompt,v=>{draft.prompt=v})
      prompt.className='mail-instruction'
      prompt.rows=2
      prompt.maxLength=1200
      prompt.addEventListener('input',()=>preview.replaceChildren())
      const generate=button(context?'Подготовить ответ':'Подготовить черновик · платно',async()=>{
        if(!prompt.value.trim()){prompt.focus();return}
        const key='ai-mail:'+number
        if(pending.has(key)||pending.has('mail:'+number))return
        const original=input.value
        pending.add(key)
        generate.disabled=prompt.disabled=lang.disabled=language.disabled=true
        preview.replaceChildren(el('small','Готовим ответ…'))
        try{
          const instruction=prompt.value.trim()
          const data=context?await returnPost('/return-draft',{...context,instruction,...(first?{language:language.value}:{})}):
            await returnPost('/mail-draft',{number,language:lang.value,instruction,...sourceContext})
          if(!preview.isConnected)return
          if(input.value!==original){
            preview.replaceChildren(el('small','Текст изменился. Черновик оставлен без изменений.'))
            return
          }
          if(unified&&!input.value.trim()){
            input.value=data.text
            input.dispatchEvent(new Event('input'))
          }else if(input.value!==data.text)suggest(data.text)
          else preview.replaceChildren()
          if(unified||data.cached){
            if(input.value===data.text)preview.replaceChildren()
            preview.prepend(el('small',data.cached?'Готовый черновик · без повторной оплаты':'Черновик готов · проверьте текст'))
          }
        }catch(error){preview.replaceChildren(el('small',error.message==='409'?
          'Переписка изменилась. Обновите письма и проверьте последнее сообщение.':
          'Черновик недоступен. Выберите готовый ответ или напишите свой.'))}
        finally{pending.delete(key);generate.disabled=prompt.disabled=lang.disabled=language.disabled=false}
      },'primary')
      generate.classList.add('mail-generate')
      const ideas=group('options')
      const scenarios=[['Первый ответ','Поблагодари за обращение. Подтверди, что мы проверим заказ. Без обещаний сроков.'],
        ['Варианты обмена','Предложи обмен как вариант и уточни пожелания. Не обещай наличие.'],
        ['Решить проблему','Уточни, какой товар получен, и попроси описать проблему.'],['Комплектность','Уточни состояние и комплектность товара.']]
      const facts=[]
      if(order&&!unified){
        if(order.paymentState==='paid')facts.push('Оплачено')
        if(order.paymentState==='refunded')facts.push('Возврат по данным заказа')
        const parts=order.handoff?.parts||[]
        if(parts.some(p=>['uploaded','exported','collected','confirmed'].includes(p.state))){
          facts.push('Есть подтверждение передачи поставщику')
          scenarios.unshift(['Уточнить этап','Опиши подтверждённый этап по каждому поставщику. Передача на склад не означает отгрузку. Не обещай дату доставки.'])
        }
        if(parts.some(p=>p.state==='issue')){
          facts.push('Есть вопрос по доставке')
          scenarios.unshift(['Проблема доставки','Извинись за неудобство и попроси подтвердить, получена ли посылка. Не заявляй об утере.'])
        }
        if(order.paymentState==='paid')scenarios.unshift(['Оплата получена','Подтверди оплату. Не обещай срок отгрузки.'])
      }
      for(const [label,idea] of scenarios){
        ideas.append(button(label,()=>{
          if(prompt.disabled)return
          prompt.value=idea
          prompt.dispatchEvent(new Event('input',{bubbles:true}))
          prompt.focus()
        }))
      }
      if(context){
        const ai=section(first?'Михалыч · первое письмо':'Михалыч · на языке клиента')
        if(first)ai.append(language)
        ai.append(prompt,group('options',generate),el('small',(first?'':'ИИ получит письмо и статусы заказа. ')+'Новый ответ платный, из кэша — бесплатно.'))
        extras.prepend(el('small','Подсказки для Михалыча'),ideas,el('small','Готовые шаблоны'))
        ai.open=true
        tools.prepend(ai)
      }else if(refund){
        prompt.rows=2
        tools.append(el('b','Михалыч'),prompt,group('options',generate))
      }else{
        const ai=section('Составить с ИИ',el('b','Личное поручение Михалычу'),
          el('small',sourceContext.thread?'ИИ получит последнее входящее, статус и поручение. Проверьте черновик.':'ИИ получит статус и поручение без переписки. Проверьте черновик.'),
          ideas,prompt,group('options',generate))
        ai.className='mail-private'
        if(facts.length)ai.querySelector('b').after(el('small',facts.join(' · ')))
        tools.prepend(ai)
      }
      translation=translationControl(number,draft,input,lang,generate,review,update,sourceContext)
    }else if(!unified)tools.append(el('small','Готовые ответы бесплатны. ИИ пока недоступен.'))
    if(refund){choices.remove();withAddress.remove()}
    tools.append(preview)
    return {tools,translation}
  }
  const mailDrafts=new Map()
  function mail(number,returnId,openReturn=true,refund=null,locale=null,channel=null,order=null,latestOrder=null){
    const copyOnly=channel==='Etsy'&&!refund&&!returnId
    const orderVersion=o=>JSON.stringify([o?.state,o?.paymentState,o?.refundedCents,o?.total,
      o?.handoff?.parts?.map(p=>[p.supplier,p.state]),o?.parcels?.map(p=>[p.code,p.event])])
    const baseline=orderVersion(order)
    let target,request,firstRevision,conversation,orderRevision
    const conversationKey=({recipient,messages,more})=>JSON.stringify([recipient,more,
      messages.map(m=>[m.id,m.at,m.thread,m.incoming]).sort()])
    function focusEditor(){
      if(!request||!panel.isConnected||refresh.disabled)return
      if(!editor.querySelector('textarea')&&target)compose(target.recipient,target.message,true)
      const input=editor.querySelector('textarea')
      if(!input){request=null;status.scrollIntoView({block:'center'});return}
      const {instruction,body,generate,language}=request
      const ai=request.ai||request.mode==='ai'
      request=null
      const privateArea=editor.querySelector('.mail-private')
      if(privateArea)privateArea.open=ai
      const prompt=privateArea?.querySelector('.mail-instruction')
      if(ai&&!prompt)report('Михалыч пока недоступен. Можно написать вручную.',true)
      const field=ai&&prompt?prompt:input
      const suggested=ai?instruction:body
      if(typeof suggested==='string'&&suggested.trim()&&(!ai||prompt)){
        if(field.value.trim()||field.disabled||pending.has(lock)||pending.has('ai-mail:'+number)){
          report('Ваш текст сохранён. Предложение Михалыча осталось в чате.',true)
        }else{
          const lang=editor.querySelector('select')
          if(!ai&&lang&&Object.hasOwn(mailLanguages,language)&&lang.value!==language){
            lang.value=language
            lang.dispatchEvent(new Event('change',{bubbles:true}))
          }
          field.value=suggested
          field.dispatchEvent(new Event('input',{bubbles:true}))
          if(ai&&generate&&prompt&&panel.isConnected&&!input.value.trim()){
            privateArea.querySelector('.mail-generate')?.click()
          }
        }
      }
      field.focus({preventScroll:true})
      field.scrollIntoView({block:'center'})
    }
    const unified=Boolean(returnId)
    let firstContact=false
    const current=group('mail-current')
    const list=group('mail-list')
    list.setAttribute('role','log')
    list.setAttribute('aria-label','Переписка по заказу '+number)
    const editor=group('mail-editor')
    const status=el('p','','feedback')
    status.setAttribute('role','status')
    const lock='mail:'+number
    const refresh=button('Обновить письма',loadMessages)
    const panel=section(unified?'Переписка · Zoho Mail':'Переписка с клиентом',status)
    if(refund){
      panel.querySelector('summary').textContent='Письмо о возврате'
      panel.append(editor,group('options',refresh))
    }else if(unified)panel.append(current,editor,list,group('options',refresh))
    else panel.append(group('options',refresh),list,editor)
    panel.className=unified?'order-mail return-chat':'order-mail'
    panel.addEventListener('input',()=>{panel.dataset.editing='true'})
    if(!unified&&!refund)panel.addEventListener('crm-compose',event=>{
      if(event.detail?.number&&event.detail.number!==number)return
      request=event.detail||{}
      panel.open=true
      if(!loaded)loadMessages()
      else focusEditor()
    })
    let assistant=false
    let loaded=false
    panel.ontoggle=()=>{if(panel.open&&!loaded)loadMessages()}
    if(unified||refund)panel.open=true
    function report(text,warning=false){
      status.className=warning?'feedback warning':'feedback'
      status.textContent=text
    }
    function compose(recipient,message,auto=false){
      if(pending.has(lock)||pending.has('ai-mail:'+number))return
      const id=message?.id||''
      const context=unified&&message?.thread?{id:returnId,message:id,thread:message.thread}:
        unified&&!id&&firstContact?{id:returnId,first:firstContact}:null
      const subject='Hollywool · Order #'+number+(message?' · в ответ на «'+message.subject+'»':'')
      const revision=context?.thread||context?.first||message?.thread||(!id&&!refund?firstRevision:null)
      const key=JSON.stringify([number,recipient,id,returnId,revision||conversation,refund?.key,copyOnly])
      const language=mailLanguage(message,locale)
      const draft=mailDrafts.get(key)||{
        text:refund?.text||'',language:refund?.text?refund.language:language.value,
        languageSource:refund?.text?'По языку заказа':language.source,prompt:refund?.prompt,attempts:new Map()
      }
      const needsReview=Boolean(draft.text&&draft.version&&draft.version!==orderRevision)
      draft.version=orderRevision
      mailDrafts.set(key,draft)
      const input=field('Текст письма',draft.text,value=>{draft.text=value;update()})
      input.removeAttribute("maxlength")
      input.rows=4
      const feedback=el('p','','feedback warning')
      feedback.setAttribute('role','status')
      const review=button(unified?'Отправить…':'Проверить письмо',()=>{
        const text=input.value.trim()
        if(pending.has('ai-mail:'+number)||review.disabled||!text||draft.attempts.has(text)||pending.has(lock))return
        const send=button('Отправить клиенту',async()=>{
          if(!send.isConnected||pending.has(lock)||draft.attempts.has(text)||!recipient||copyOnly)return
          if(latestOrder&&baseline!==orderVersion(latestOrder())){
            editor.replaceChildren(el('p','Заказ изменился. Откройте заказ заново и проверьте текст.','feedback warning'))
            return
          }
          pending.add(lock)
          draft.attempts.set(text,'Отправка началась. Проверьте отправленные письма.')
          editor.replaceChildren(el('p','Отправляем письмо…'))
          refresh.disabled=true
          let state
          try{
            if(!revision&&!refund&&!unified){
              const check=await returnPost('/mail',{number,action:'list'})
              if(!panel.isConnected||conversationKey(check)!==conversation)throw Error('409')
            }
            const data=await returnPost('/mail',{number,action:'send',recipient,id,text,...(revision?{thread:revision}:{}),...(orderRevision?{orderRevision}:{})})
            state=data.state
          }catch(error){state=error.message==='409'?'stale':'unknown'}
          finally{pending.delete(lock);refresh.disabled=false}
          if(state==='stale'){
            editor.replaceChildren(el('p','Заказ или переписка изменились. Письмо не отправлено. Обновите письма.','feedback warning'))
            draft.attempts.delete(text)
            target=null
            loaded=false
          }else if(state==='accepted'){
            target=null
            loaded=false
            delete panel.dataset.editing
            mailDrafts.delete(key)
            if(refund){notifiedRefunds.add(refund.key);refresh.remove();report('')}
            if(unified){current.replaceChildren();list.replaceChildren();refresh.textContent='Показать переписку'}
            editor.replaceChildren(el('p','Zoho принял письмо для '+recipient+'. Доставка пока не подтверждена.','feedback'))
          }else{
            const reason=state==='duplicate'?'Повтор заблокирован.':state==='pending'?'Отправка ещё обрабатывается.':'Результат отправки неизвестен.'
            draft.attempts.set(text,reason+' Проверьте «Отправленные» в Zoho перед дальнейшими действиями.')
            if(panel.isConnected)compose(recipient,message)
          }
        },'primary')
        editor.replaceChildren(el('strong','Проверьте перед отправкой'),el('p','Кому · '+recipient),
          el('b','Тема · Hollywool · Order #'+number),
          el('small','Язык редактора · '+draft.language.toUpperCase()),el('p',text,'event'),group('options',button('Изменить',()=>compose(recipient,message)),send))
        editor.scrollIntoView({block:'nearest'})
      },'primary')
      function update(){
        const text=input.value.trim()
        const oversized=new TextEncoder().encode(text).length>6000
        feedback.textContent=oversized?'Сократите письмо до 6000 байт.':draft.attempts.get(text)||''
        review.disabled=oversized||!text||draft.attempts.has(text)
      }
      update()
      const extras=unified?section('Шаблоны и адрес возврата'):null
      const sourceContext=copyOnly?{channel:'Etsy'}:!unified&&message?.thread?{message:id,thread:message.thread}:{}
      const {tools,translation}=writingTools(number,draft,input,assistant&&(!unified||Boolean(context&&openReturn)),context,extras,refund,review,update,order,sourceContext)
      const actions=group('options',...(copyOnly?[]:[review]))
      if(unified||copyOnly){
        input.rows=4
        const copyLabel=copyOnly?'Скопировать для Etsy':'Копировать'
        const copy=button(copyLabel,async()=>{
          try{await navigator.clipboard.writeText(input.value);copy.textContent='Скопировано'}
          catch{input.focus();input.select()}
        })
        copy.disabled=!input.value
        input.addEventListener('input',()=>{copy.disabled=!input.value;copy.textContent=copyLabel})
        actions.prepend(copy)
      }else if(!refund)actions.prepend(button('Свернуть',()=>editor.replaceChildren()))
      editor.replaceChildren(el('small',copyOnly?'Сообщение для Etsy':'Кому · '+recipient))
      if(needsReview)editor.append(el('p','Заказ изменился. Проверьте сохранённый черновик.','feedback warning'))
      if(!copyOnly&&(!unified||!auto))editor.append(el('b',subject))
      if(unified&&!auto)current.hidden=!context?.thread
      if(context?.thread&&openReturn&&message.checkSuggestion&&!input.value){
        const hint=group('options')
        editor.append(hint)
        returnPost('/return-suggestion',context).then(data=>{
          if(!hint.isConnected||!data.text||input.value)return
          hint.append(button('Вставить ответ · Shopware',()=>{
            if(input.value||pending.has('ai-mail:'+number))return
            input.value=data.text
            input.dispatchEvent(new Event('input'))
          }))
          input.addEventListener('input',()=>hint.remove(),{once:true})
        }).catch(()=>hint.remove())
      }
      if(unified)editor.append(tools)
      if(!unified&&!refund)editor.append(el('b','Текст для клиента'))
      editor.append(input)
      if(translation)editor.append(translation)
      editor.append(feedback,actions)
      if(!unified)editor.append(tools)
      if(extras)editor.append(extras)
      if(!auto)editor.scrollIntoView({block:'nearest'})
    }
    function entry(message,recipient,pinned=false){
      const body=el('p',message.summary,'event')
      const date=new Date(Number(message.at))
      const time=message.at&&Number.isFinite(date.getTime())?date.toLocaleString('ru-RU',pinned?{day:'2-digit',month:'2-digit',hour:'2-digit',minute:'2-digit'}:undefined):''
      const read=button('Читать полностью',async()=>{
        read.disabled=true
        try{
          const data=await returnPost('/mail',{number,action:'read',id:message.id})
          body.textContent=data.text
          read.remove()
        }catch{read.textContent='Повторить чтение';read.disabled=false}
      })
      if(pinned){
        return group('mail-entry',group('mail-meta',el('small','Входящее · '+time),read),body)
      }
      const actions=group('options',read)
      if(recipient&&message.canReply===true&&message.incoming&&message.thread)actions.append(button('Ответить',()=>compose(recipient,message)))
      return group('mail-entry mail-bubble'+(message.incoming?'':' sent'),
        el('small',(message.incoming?'Клиент':'Hollywool')+' · '+time),el('b',message.subject),body,actions)
    }
    async function loadMessages(){
      if(refresh.disabled||pending.has('ai-mail:'+number))return
      if(pending.has(lock)){report('Письмо отправляется. Обновите почту чуть позже.');return}
      loaded=refresh.disabled=true
      target=null
      firstRevision=null
      report('Загружаем письма…')
      current.replaceChildren()
      current.hidden=false
      refresh.textContent='Обновить письма'
      list.replaceChildren()
      editor.replaceChildren()
      try{
        if(copyOnly){
          panel.querySelector('summary').textContent='Сообщение в Etsy'
          refresh.hidden=true
          report('Почта не подтверждена. Отправьте текст в чате Etsy.')
          assistant=true
          target={recipient:''}
          compose('',null,true)
          return
        }
        const {messages,recipient,more,first,assistant:available,orderRevision:version}=await returnPost('/mail',{number,action:'list'})
        if(!panel.isConnected)return
        assistant=available===true
        orderRevision=version
        conversation=conversationKey({recipient,messages,more})
        report(recipient||'Получатель не подтверждён. Отправка недоступна.',!recipient)
        if(refund){
          if(!recipient)return
          report('Черновик · проверьте перед отправкой')
          compose(recipient,null,true)
          return
        }
        if(unified){
          const latest=messages.find(m=>m.incoming&&m.thread&&m.canReply)
          firstContact=!more&&!messages.some(m=>m.incoming)&&first
          const history=section('История · '+(messages.length-(latest?1:0)))
          history.className='mail-history'
          for(const m of [...messages].sort((a,b)=>Number(b.at)-Number(a.at))){
            if(m!==latest)history.append(entry(m,recipient))
          }
          if(latest&&recipient){
            history.append(group('options',button('Новое письмо',()=>compose(recipient)),button('К ответу',()=>compose(recipient,latest))))
            if(messages.length===1)history.querySelector('summary').textContent='Другие действия'
          }
          if(history.childElementCount>1)list.append(history)
          if(latest)current.append(entry(latest,recipient,true))
          if(!recipient)return
          if(latest||firstContact){
            report('')
            compose(recipient,latest,true)
          }else{
            report('Выберите письмо для ответа в истории.',true)
            history.open=true
            list.append(group('options',button('Новое письмо',()=>compose(recipient))))
          }
          if(more)list.append(el('small','Показана часть переписки. Остальные письма доступны в Zoho.'))
          return
        }
        if(more)list.append(el('small','Показана часть переписки. Остальные письма доступны в Zoho.'))
        if(!messages.length){
          list.append(el('small','Писем с номером заказа в теме не найдено. Сверяем также адрес клиента. Письмо без номера может быть в обращении по переписке.'))
          const claim=panel.closest('.order-mail-card')?.querySelector('.claim-panel')
          if(claim)list.append(button('К обращению',()=>claim.querySelector('.claim-read')?.focus()))
        }
        for(const m of [...messages].sort((a,b)=>Number(a.at)-Number(b.at)))list.append(entry(m,recipient))
        if(recipient){
          list.append(group('options',button('Новое письмо',()=>compose(recipient))))
          const latest=messages.find(m=>m.incoming&&m.thread&&m.canReply)
          firstRevision=first
          target={recipient,message:latest}
          panel.dispatchEvent(new CustomEvent('crm-can-reply',{detail:{canReply:Boolean(latest)}}))
          if(latest||request)compose(recipient,latest,true)
        }
        list.scrollTop=list.scrollHeight
      }catch{loaded=false;report('Почта временно недоступна. Обновите письма позже.',true)}
      finally{refresh.disabled=false;focusEditor()}
    }
    return panel
  }

  const returnOps=payload=>returnPost('/return-ops',payload)
  function createReturn(number,openList){
    const body=group('')
    const box=section('Создать возврат или обмен',body)
    box.className='return-ops'
    box.ontoggle=()=>{
      if(box.open&&!body.childElementCount)loadOptions()
    }
    const key='create-return:'+number
    async function loadOptions(){
      body.replaceChildren(el('small','Сверяем позиции заказа…'))
      try{
        const {items}=await returnOps({action:'options',number})
        if(!Array.isArray(items))throw Error()
        if(!items.length){body.replaceChildren(el('small','Нет доступных позиций.'));return}
        const type=select('Вид заявки',{return:'Возврат',exchange:'Обмен'})
        const reason=select('Причина обращения',{'':'Выберите причину',...returnReasons})
        const form=group('',el('small','Укажите количество для каждой позиции. Оставьте 0 для остальных.'))
        const rows=items.map(item=>{
          const qty=el('input')
          qty.type='number';qty.inputMode='numeric';qty.min='0';qty.max=String(item.quantity);qty.value='0';qty.required=true
          qty.setAttribute('aria-label','Вернуть · '+item.name)
          form.append(group('return-line',group('',el('b',item.name),el('small','Доступно · '+item.quantity)),qty))
          return {item,qty}
        })
        const error=el('small','','warning')
        error.setAttribute('role','alert')
        form.append(type,reason,error,group('options',button('Проверить заявку',()=>{
          const lines=[],review=group('',el('strong','Заказ №'+number+' · '+returnTypes[type.value]))
          for(const {item,qty} of rows){
            if(!qty.reportValidity())return
            const quantity=Number(qty.value)
            if(quantity){
              lines.push({id:item.id,quantity})
              review.append(el('p',item.name+' × '+quantity,'event'))
            }
          }
          if(!lines.length){error.textContent='Выберите хотя бы одну позицию.';return}
          if(!reason.value){error.textContent='Укажите причину.';reason.focus();return}
          error.textContent=''
          const payload={action:'create',number,lines,type:type.value,reason:reason.value}
          review.append(el('p',returnReasons[reason.value]),el('small','Создание заявки не возвращает деньги и не меняет остатки.'),
            group('options',button('Изменить',()=>body.replaceChildren(form)),button('Создать заявку',()=>create(payload),'primary')))
          body.replaceChildren(review)
        },'primary')))
        body.replaceChildren(form)
      }catch{body.replaceChildren(el('small','Список товаров недоступен.'),button('Повторить сверку',loadOptions))}
    }
    async function create(payload){
      if(pending.has(key)||!box.isConnected)return
      pending.add(key)
      body.replaceChildren(el('small','Создаём заявку…'))
      try{
        const result=await returnOps(payload)
        if(result.state!=='created')throw Error()
        body.replaceChildren(el('b','Заявка создана.'))
      }catch{
        body.replaceChildren(el('p','Создание не подтверждено. Проверьте заявки заказа перед повтором.','notice'))
      }finally{pending.delete(key)}
      body.append(group('options',button('Открыть заявки заказа',openList)))
    }
    return group('crm-work return-work',group('card panel',box))
  }

  const attemptedRefunds=new Set()
  function refundPanel(r,order){
    const body=group('')
    const check=button('Проверить платёж',quote)
    const box=section('Деньги · сверка и возврат',group('options',check),body)
    box.className='return-ops'
    const key='return:'+r.id
    async function quote(){
      if(check.disabled||pending.has(key))return
      check.disabled=true
      body.replaceChildren(el('small','Запрашиваем платёж…'))
      try{
        const data=await returnOps({action:'quote',id:r.id})
        const valid=n=>Number.isSafeInteger(n)&&n>=0
        const money=n=>valid(n)&&data.currency?(n/100).toLocaleString('ru-RU',{minimumFractionDigits:2,maximumFractionDigits:2})+' '+data.currency:'Нет данных'
        const known=Object.hasOwn(paymentNames,data.provider)
        if(known&&order&&data.sandbox===false&&data.currency==='EUR'&&box.isConnected){
          const live=ownerRefund(order,data)
          box.replaceWith(live)
          live.open=true
          return
        }
        const provider=known?paymentNames[data.provider]:'Провайдер неизвестен'
        const paymentStates={paid:'Оплачено',succeeded:'Оплачено',completed:'Завершено',confirmed:'Подтверждено',
          pending:'В обработке',refunded:'Возвращено',partially_refunded:'Частичный возврат',unknown:'Статус неизвестен'}
        const attempt=JSON.stringify([r.id,data.token])
        body.replaceChildren(el('b',provider),el('small',Object.hasOwn(paymentStates,data.state)?paymentStates[data.state]:data.state||'Статус неизвестен'))
        if(data.sandbox===true)body.append(el('b','Тестовый режим · деньги не списываются','signal info'))
        for(const [name,value] of [['Оплачено',data.paid],['Возвращено',data.refunded],['В обработке',data.pending],['Остаток',data.remaining],['По заявке',data.proposed]]){
          body.append(group('return-line',el('span',name),el('b',money(value))))
        }
        if(data.reason)body.append(el('small',data.reason))
        if(attemptedRefunds.has(attempt)){
          body.append(el('small','По этой сверке уже отправлен запрос. Повтор заблокирован.'))
          return
        }
        if(data.sandbox!==true||!known||!valid(data.proposed)||!data.proposed||data.canRefund!==true||!valid(data.remaining)||!data.remaining||
           typeof data.token!=='string'||!data.token||!data.currency){
          body.append(el('small','Возврат недоступен. Доступна только сверка.'))
          return
        }
        const cap=Math.min(data.remaining,data.proposed)
        const amount=el('input')
        amount.inputMode='decimal';amount.placeholder='Сумма · '+data.currency
        amount.setAttribute('aria-label','Сумма возврата')
        function fill(n){amount.value=(n/100).toFixed(2).replace('.',',')}
        const choices=group('options')
        choices.append(button('Вся доступная сумма · '+money(cap),()=>fill(cap)))
        const error=el('small','','warning')
        const edit=group('',el('small','Введите сумму частичного возврата или выберите готовую сумму.'),choices,amount,error)
        const review=group('')
        edit.append(group('options',button('Проверить сумму',()=>{
          const parts=amount.value.trim().match(/^(\d+)(?:[.,](\d{1,2}))?$/)
          const cents=parts&&Number(parts[1])*100+Number((parts[2]||'').padEnd(2,'0'))
          if(!valid(cents)||!cents||cents>cap){
            error.textContent='Введите сумму больше нуля и не больше '+money(cap)+'.'
            amount.focus();return
          }
          error.textContent=''
          const confirm=button('Подтвердить тестовый возврат',async()=>{
            if(pending.has(key)||attemptedRefunds.has(attempt)||!confirm.isConnected)return
            attemptedRefunds.add(attempt)
            pending.add(key)
            check.disabled=true
            body.replaceChildren(el('small','Проверяем результат…'))
            let state
            try{
              const response=await returnOps({action:'refund',id:r.id,token:data.token,amount:cents})
              state=response.state
            }catch(error){state=error.message==='409'?'stale':'unknown'}
            finally{pending.delete(key);check.disabled=false}
            const result=state==='confirmed'?'Тестовый возврат подтверждён.':state==='pending'?'Операция в обработке.':state==='duplicate'?'Повтор заблокирован.':'Результат не подтверждён.'
            body.replaceChildren(el('b',money(cents)+' · '+result),el('small','Обновите платёж перед дальнейшими действиями.'))
          },'primary')
          review.replaceChildren(el('b','Тестовый возврат · №'+r.orderNumber),el('p',provider+' · '+money(cents),'event'),
            group('options',button('Изменить сумму',()=>review.replaceChildren(edit)),confirm))
        })))
        review.append(edit)
        body.append(review)
      }catch{body.replaceChildren(el('p','Платёж не удалось сверить. Возврат недоступен.','notice'))}
      finally{check.disabled=false}
    }
    return box
  }

  async function returns(host,view,go,openOrder,orders){
    const panel=(...children)=>group('card panel',...children)
    const options=(...children)=>group('options',...children)
    const hint=text=>el('p',text,'hint')
    const notice=text=>el('p',text,'notice')
    const badge=(text,tone)=>el('span',text,'signal '+tone)
    const heading=text=>el('h2',text)
    const open=(page,id)=>go(page,undefined,id)
    const customer=n=>orders.find(o=>o.number===n)?.customer?.name
    const linkOrder=n=>orders.some(o=>o.number===n)?button('Заказ №'+n+' →',()=>openOrder(n)):el('b','Заказ №'+n)
    function alert(text){
      host.replaceChildren(notice(text),button('Повторить сверку',read))
    }
    async function read(){
      host.replaceChildren(hint('Запрашиваем заявки и остатки…'))
      try{
        const data=await returnPost('/returns',{})
        if(host.isConnected)display(data)
      }catch{if(host.isConnected)alert('Возвраты временно недоступны. Остатки не подтверждены.')}
    }
    async function apply(r,command){
      const key='return:'+r.id
      if(pending.has(key)||!host.isConnected)return
      pending.add(key)
      host.replaceChildren(hint('Сохраняем в CRM…'))
      try{
        const data=await returnPost('/return-action',{id:r.id,generation:r.generation,version:r.version,...command})
        if(!host.isConnected)return
        display(data)
        host.prepend(badge('Сохранено в CRM','ok'))
        host.scrollIntoView({block:'start'})
      }catch(e){
        if(host.isConnected)alert(e.message==='409'?'Данные изменились. Сверьте заявку перед следующим действием.':'Результат не подтверждён. Сначала сверьте остатки, не повторяйте действие.')
      }finally{pending.delete(key)}
    }
    function operation(r,label,command,confirmation){
      const box=group('')
      const start=button(label,()=>{
        const value=typeof command==='function'?command():command
        if(!value)return
        if(!confirmation){apply(r,value);return}
        const confirm=button('Подтвердить',()=>apply(r,value),'primary')
        const cancel=button('Отмена',()=>{box.replaceChildren(options(start));start.focus()})
        box.replaceChildren(notice(confirmation(value)),options(confirm,cancel))
        cancel.focus()
      },'primary')
      box.append(options(start))
      return box
    }
    function stockRow(unit){
      const location=unit.state==='transit'?'→ '+lookup(destinations,unit.target):lookup(destinations,unit.location)
      const row=button('',()=>open('stockUnit',unit.id),'row')
      row.append(group('unit',el('b',unit.name),el('small','№'+unit.orderNumber+' · '+lookup(grades,unit.condition)),
        el('small',location),badge(lookup(inventoryStates,unit.state),({available:'ok',transit:'info',reserved:'info',quarantine:'warn'})[unit.state]||'')),el('i','›'))
      return row
    }
    function requestRow(r,units,balance){
      const row=button('',()=>open('returnCase',r.id),'row')
      const title=['№'+r.orderNumber,customer(r.orderNumber)].filter(Boolean).join(' · ')
      const first=r.items[0]?.name||(typeof r.lines==='string'&&r.lines)||lookup(returnTypes,r.type)
      const count=r.items.length>1?' +'+(r.items.length-1):''
      const text=group('unit',el('b',title),el('small',[requestDate(r.createdAt),first+count].filter(Boolean).join(' · '),'return-product'),
        el('small',lookup(warehouseNames,r.warehouse)+' → '+lookup(destinations,r.destination)))
      text.append(el('small',window.crmOps.next(r,units)))
      if(balance){
        const states={paid:'Оплачено',partially_refunded:'Частичный возврат',refunded:'Платёж возвращён'}
        const verified=!balance.sandbox&&Object.hasOwn(paymentNames,balance.provider)&&Object.hasOwn(states,balance.state)
        const when=new Date(balance.checked).toLocaleTimeString('ru-RU',{hour:'2-digit',minute:'2-digit'})
        text.append(el('small',when+' · '+(verified?paymentNames[balance.provider]+' · '+states[balance.state]:balance.reason),verified?'':'warning'))
      }
      text.append(badge(lookup(returnTypes,r.type),'info'),badge(lookup(requestStates,r.status),r.status==='submitted'?'warn':''))
      row.append(text,el('i','›'))
      return row
    }
    function list(data,stock){
      const rows=stock?data.stock:data.returns.filter(r=>!view.order||r.orderNumber===view.order.number)
      const jump=stock?button('Все возвраты →',()=>go('returns')):button('Свой склад · '+data.stock.length+' →',()=>go('inventory'))
      host.append(group('toolbar',el('b',view.order?'№'+view.order.number:'Всего · '+rows.length),jump))
      if(!stock&&!view.order){
        const byNumber=new Map()
        for(const r of rows)byNumber.set(r.orderNumber,(byNumber.get(r.orderNumber)||0)+1)
        const leads=orders.filter(o=>o.claim?.caseId&&['return','exchange','refund','damage','missing'].includes(o.claim.intent)&&!o.receipt)
          .sort((a,b)=>b.claim.received-a.claim.received)
        if(leads.length){
          const groupBox=section('Обращения из почты · '+leads.length)
          groupBox.open=true
          groupBox.append(hint('Письмо не создаёт вторую заявку. Откройте заказ, чтобы проверить товары и историю.'))
          for(const o of leads){
            const type={return:'Возврат',exchange:'Обмен',refund:'Возврат денег',damage:'Повреждение',missing:'Не получено'}[o.claim.intent]
            const existing=byNumber.get(o.number)
            const reason=existing?'В Shopware заявок по заказу · '+existing:'В списке заявок нет'
            const b=button('',()=>openOrder(o.number),'row')
            b.append(group('unit',el('b',type+' · №'+o.number),el('small',reason+(o.claim.stale?' · данные устарели':''))),el('i','›'))
            groupBox.append(b)
          }
          host.append(groupBox)
        }
      }
      if(!data.fulfillmentReady)host.append(hint('Фулфилмент пока не подтверждён.'))
      if(stock)host.append(hint('Поштучный учёт в CRM. Доступность на сайте не меняется.'))
      if(data.returnCreate&&!stock&&view.order)host.append(createReturn(view.order.number,read))
      if(!rows.length){host.append(panel(el('b',stock?'Склад пока пуст':'Заявок пока нет')));return}
      const search=el('input')
      search.type='search'
      search.placeholder='Номер заказа, имя или товар'
      search.setAttribute('aria-label',search.placeholder)
      search.value=view.q
      const filters=stock?{all:'Все состояния',...inventoryStates}:{all:'Все заявки',open:'В работе',...requestStates}
      const filter=select('Статус',filters)
      filter.value=view.filters.state||'all'
      const result=group('')
      const balances=view.paymentChecks??=new Map()
      for(const [id,value] of balances)if(Date.now()-value.checked>=120000||
        !rows.some(r=>r.id===id&&r.generation===value.generation))balances.delete(id)
      let matches=[],checking=false
      const reconcile=button('Сверить платежи',async()=>{
        if(reconcile.disabled)return
        const batch=matches.filter(r=>!balances.has(r.id)).slice(0,6)
        if(!batch.length)return
        checking=reconcile.disabled=true
        pending.add('balances')
        progress.textContent='Проверяем платежи…'
        try{
          const data=await returnOps({action:'balances',ids:batch.map(r=>r.id)})
          if(!host.isConnected)return
          for(const row of batch)if(data.balances?.[row.id])balances.set(row.id,{...data.balances[row.id],generation:row.generation,checked:Date.now()})
          progress.textContent='Статусы по заказам · без перевода денег'
        }catch{progress.textContent='Не удалось проверить платежи. Повторите сверку.'}
        finally{pending.delete('balances');checking=false;filterList()}
      })
      const progress=el('small','')
      const byReturn=new Map()
      if(!stock)for(const unit of data.stock){
        if(!byReturn.has(unit.returnId))byReturn.set(unit.returnId,[])
        byReturn.get(unit.returnId).push(unit)
      }
      function filterList(){
        view.q=search.value
        view.filters.state=filter.value
        const q=search.value.trim().toLowerCase().replace(/^№/,'')
        matches=rows.filter(r=>(filter.value==='all'||(!stock&&filter.value==='open'&&['submitted','address_sent','received'].includes(r.status))||filter.value===(stock?r.state:r.status))&&
          [r.orderNumber,customer(r.orderNumber),...(stock?[r.name,r.id,r.reference]:[r.lines,...r.items.map(i=>i.name)])]
            .some(v=>String(v||'').toLowerCase().includes(q)))
        const remaining=matches.filter(r=>!balances.has(r.id)).length
        reconcile.disabled=checking||!remaining
        reconcile.hidden=!matches.length
        reconcile.textContent=remaining?'Сверить платежи · '+Math.min(remaining,6):'Статусы загружены'
        result.replaceChildren(matches.length?group('card',...matches.map(stock?stockRow:r=>requestRow(r,byReturn.get(r.id)||[],balances.get(r.id)))):hint('Совпадений нет.'))
      }
      search.oninput=filterList
      filter.onchange=filterList
      host.append(search,filter)
      if(!stock)host.append(options(reconcile),progress)
      host.append(result)
      filterList()
    }
    function statusEditor(r){
      const allowed={
        submitted:['address_sent','received','rejected'],
        address_sent:['received','rejected'],
        received:['closed']
      }
      const transitions=Object.hasOwn(allowed,r.status)?allowed[r.status]:[]
      if(!transitions.length)return hint('Работа с заявкой завершена.')
      const booked=r.items.length>0&&r.items.every(i=>i.received===i.quantity)
      const choices=transitions.filter(s=>s==='received'?booked:s!=='rejected'||!r.items.some(i=>i.received))
      const evidence={
        address_sent:'Адрес возврата уже отправлен клиенту?',
        received:'Все позиции получены, проверены и учтены на складе?',
        closed:'Обмен или возврат денег подтверждён и вопрос с клиентом решён?',
        rejected:'Товары не приняты на склад и основание для отказа проверено?'
      }
      const actions=options()
      const review=group('')
      for(const status of choices)actions.append(button(requestStates[status],()=>{
        const confirm=button('Подтвердить статус',async()=>{
          const key='return:'+r.id
          if(pending.has(key)||!confirm.isConnected)return
          pending.add(key)
          host.replaceChildren(hint('Обновляем статус…'))
          try{
            const data=await returnOps({action:'status',id:r.id,generation:r.generation,status})
            if(data.state!=='updated')throw Error()
            if(host.isConnected)await read()
          }catch{if(host.isConnected)alert('Изменение статуса не подтверждено. Сверьте заявку.')}
          finally{pending.delete(key)}
        },'primary')
        review.replaceChildren(notice(requestStates[status]+' · '+evidence[status]),
          options(button('Отмена',()=>review.replaceChildren()),confirm))
      }))
      const box=section('Изменить статус заявки',hint('Отметка не отправляет письмо и не изменяет платёж.'),actions,review)
      box.className='return-ops'
      if(!booked&&transitions.includes('received'))box.append(hint('Чтобы отметить получение, примите все позиции на склад.'))
      return box
    }
    function requestDetail(data,r){
      const status=lookup(requestStates,r.status)
      const info=panel(group('toolbar',linkOrder(r.orderNumber),badge(status,r.status==='submitted'?'warn':r.status==='rejected'?'risk':'ok')),
        el('b',customer(r.orderNumber)||lookup(returnTypes,r.type)),
        hint([requestDate(r.createdAt),lookup(returnTypes,r.type),lookup(warehouseNames,r.warehouse)].filter(Boolean).join(' · ')),
        el('p',Object.hasOwn(returnReasons,r.reason)?returnReasons[r.reason]:r.reason||'Причина не указана'),el('p',r.note||'','event'))
      info.append(el('small',r.customerMailState==='sent'?'Подтверждение заявки отправлено':'Отправка подтверждения не проверена'))
      info.append(el('b','Следующий шаг'),hint(window.crmOps.next(r,data.stock.filter(u=>u.returnId===r.id))))
      if(data.returnWriter)info.append(statusEditor(r))
      else info.append(hint('Статус Shopware доступен только для чтения.'))
      const linked=orders.filter(o=>o.number===r.orderNumber)
      host.append(info,panel(refundPanel(r,linked.length===1?linked[0]:null)),
        panel(mail(r.orderNumber,r.id,['submitted','address_sent','received'].includes(r.status))),heading('Склад'))
      const units=data.stock.filter(u=>u.returnId===r.id)
      const route=panel(el('small','Куда вернуть товар'),el('b',lookup(destinations,r.destination)))
      if(!r.blocked&&!units.length&&(r.status==='submitted'||r.destination==='unassigned')){
        const destinationsToOffer=['home',...(data.fulfillmentReady?['fulfillment']:[])].filter(d=>r.destination!==d)
        for(const destination of destinationsToOffer)route.append(operation(r,'Выбрать · '+destinations[destination],
          {action:'route',destination},()=>destinations[destination]+'. Сохранить только в CRM? Клиенту письмо не отправится.'))
      }
      if(!data.fulfillmentReady)route.append(hint('Фулфилмент пока недоступен.'))
      host.append(route,heading('Приёмка'))
      if(r.blocked)host.append(notice('Приёмка заблокирована. Проверьте статус и позиции в Shopware.'))
      else if(r.destination==='unassigned')host.append(hint('Сначала выберите место возврата.'))
      if(!r.items.length)host.append(panel(el('p',typeof r.lines==='string'&&r.lines||'Нет подтверждённых позиций.')))
      for(const item of r.items){
        const left=item.quantity-item.received
        const line=panel(el('b',item.name),hint('Принято '+item.received+' из '+item.quantity))
        if(!r.blocked&&left>0&&(r.destination==='home'||(r.destination==='fulfillment'&&data.fulfillmentReady))){
          const grade=select('Состояние товара',{'':'Выберите состояние',...grades})
          const qty=el('input')
          qty.type='number';qty.inputMode='numeric';qty.min='1';qty.max=String(Math.min(100,left));qty.value='1'
          qty.setAttribute('aria-label','Количество для приёмки')
          line.append(el('small','Количество'),qty,grade,operation(r,'Принять на склад',()=>{
            if(!qty.value||!qty.reportValidity()){qty.focus();return}
            if(!grade.value){grade.focus();return}
            return {action:'inspect',line:item.line,quantity:Number(qty.value),condition:grade.value}
          },v=>item.name+' · '+v.quantity+' шт. · '+grades[v.condition]+' · '+lookup(destinations,r.destination)+'. Комплектность проверена?'))
        }
        host.append(line)
      }
      if(units.length)host.append(heading('На учёте · '+units.length),group('card',...units.map(stockRow)))
    }
    function unitDetail(data,u){
      const r=data.returns.find(x=>x.id===u.returnId)
      host.append(panel(el('b',u.name),hint('Экземпляр · '+u.id),badge(lookup(inventoryStates,u.state),'info'),
        badge(lookup(grades,u.condition),''),el('p',lookup(destinations,u.location)),
        el('small',u.reference?(u.state==='sold'?'Продажа · ':'Резерв · ')+u.reference:'')))
      if(!r){host.append(notice('Исходная заявка недоступна. Действия приостановлены.'));return}
      host.append(button('Открыть заявку №'+u.orderNumber+' →',()=>open('returnCase',r.id)))
      const args={unit:u.id}
      if(u.state==='available'){
        const ref=el('input')
        ref.placeholder='Заказ или основание резерва'
        ref.setAttribute('aria-label',ref.placeholder);ref.maxLength=100
        host.append(panel(el('b','Резерв'),ref,operation(r,'Зарезервировать',()=>{
          if(!ref.value.trim()){ref.focus();return}
          return {...args,action:'reserve',reference:ref.value.trim()}
        },v=>'Закрепить экземпляр за «'+v.reference+'»?')))
        const moves=panel(el('b','Перемещение'))
        for(const target of ['home','external',...(data.fulfillmentReady?['fulfillment']:[])].filter(t=>t!==u.location)){
          moves.append(operation(r,'В путь · '+destinations[target],{...args,action:'transfer',target},
            ()=>destinations[target]+'. Экземпляр будет недоступен до подтверждения приёмки.'))
        }
        host.append(moves)
      }else if(u.state==='reserved'){
        host.append(panel(operation(r,'Отметить продажу',{...args,action:'sold'},()=>'Убрать проданный экземпляр из остатка?'),
          operation(r,'Снять резерв',{...args,action:'release'},()=>'Сделать экземпляр доступным снова?')))
      }else if(u.state==='transit'&&u.target==='fulfillment'&&!data.fulfillmentReady){
        host.append(notice('Подтверждение склада временно недоступно.'))
      }else if(u.state==='transit'){
        host.append(panel(el('b','Назначение · '+lookup(destinations,u.target)),
          operation(r,'Подтвердить получение',{...args,action:'confirm'},()=>'Экземпляр действительно получен в месте назначения?')))
      }else if(u.state==='quarantine')host.append(notice('Товар на проверке. Продажа недоступна.'))
      host.append(hint('Действия влияют только на учёт в CRM. Отправка поставщику и платежи не выполняются.'))
    }
    function display(data){
      host.replaceChildren()
      if(view.page==='returns'||view.page==='inventory')list(data,view.page==='inventory')
      else{
        const unit=view.page==='stockUnit'
        const record=(unit?data.stock:data.returns).find(x=>x.id===view.ref)
        if(!record){alert('Запись не найдена.');return}
        if(unit)unitDetail(data,record)
        else requestDetail(data,record)
      }
    }
    await read()
  }
  function taskSummary(order){
    const w=order.work
    if(!w||!Object.hasOwn(states,w.status))return 'Статус задачи недоступен'
    const history=[...(w.events||[])].sort((a,b)=>b.at-a.at).slice(0,5)
    return [states[w.status]+(w.due?' · Проверить '+stamp(w.due)+' · Париж':''),
      ...history.map(e=>stamp(e.at)+' · '+(events[e.action]||'Изменение')+(e.text?' · '+e.text.slice(0,240):''))].join('\n')
  }
  window.crmTools={operator:command=>returnPost('/operator',command),etsyDeliveryAck:(number,key)=>returnPost('/mail',{action:'etsy_delivery_ack',number,key}),taskSummary,chatLetter,chatTask,dialog:data=>returnPost('/assistant-chat',data),orderState:data=>returnPost('/order-state',data),activityRead:(action,keys)=>returnPost('/activity-read',{action,keys}),clubBalance:number=>returnPost('/club-balance',{number}),billing,pnl,ownerRefund,claimPanel,catalogLookup,catalogPage,createReturn,mail,returns,mark,mount,inbox,profile,busy:()=>pending.size>0||!!document.querySelector('.return-ops[open],.order-mail[open]:not(.return-chat),.return-chat[data-editing],.line-editor[open] .catalog:not([hidden])'),clear:()=>{drafts.clear();mailDrafts.clear();attemptedRefunds.clear()}}
})()
