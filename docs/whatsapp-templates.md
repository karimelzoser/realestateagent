# WhatsApp templates to submit to Meta

WhatsApp only lets you start a conversation with an approved template. These are **drafts I wrote, not reviewed by a native sales manager or approved by Meta**. Rewrite them in your brokerage's tone, then submit them in WhatsApp Manager. Use the names below (or change the env vars in `.env`).

Language: Arabic (`ar`). Each body uses numbered variables.

## ask_first_touch (category: Marketing)
```
أهلاً {{1}}، معاك {{3}} من {{2}}. شفنا إنك سألت عن عقار عندنا. تحب أقولك على المتاح دلوقتي؟
لو مش عايز رسايل ابعت "إيقاف".
```
{{1}} lead name, {{2}} brokerage, {{3}} agent name. Meta charges the marketing rate for this one.

## ask_followup (category: Marketing)
```
أهلاً {{1}}، معاك {{2}}. لسه عندنا وحدات متاحة تناسب طلبك، تحب أبعتلك التفاصيل؟
لو مش عايز رسايل ابعت "إيقاف".
```

## ask_handoff (category: Utility, sent to the consultant's own number)
```
عميل جاهز للمتابعة: {{1}} ({{2}}). الملخص: {{3}}
```
The consultant must have messaged the business number in the last 24 hours, or this template is the only way to reach them.

## Rules the code already follows
- First touch goes only to leads that have a consent record.
- "إيقاف" / stop / unsubscribe is detected in code before the model runs, and stops all messages.
- Two follow-ups at most, 24 hours apart, then the lead goes dormant.
