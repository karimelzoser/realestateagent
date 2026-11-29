# RAG test queries

Paste these into Admin > Knowledge > Test retrieval, one at a time, after the fourteen documents are indexed. Each line names the document and section the answer should come from.

The app runs hybrid retrieval: keyword scoring on normalized Arabic and English tokens plus vector similarity, then a reranker. The expectations below were checked against the keyword layer alone, so the live result may put a different section of the same document first. What matters is that the source is right and the price is absent.

| # | Ask this | Expect the answer from | What it proves |
| --- | --- | --- | --- |
| 1 | two bedroom apartment in New Cairo | Nile Garden Residences > Overview / Unit types | English query, project guide, sizes not prices |
| 2 | عايز شقة غرفتين في التجمع الخامس | Almanar Residence or Nile Garden > Overview, or ملخصات المشاريع | Arabic query crossing into a project guide |
| 3 | what does semi-finished mean | Handover finishing and maintenance > What the finishing labels mean | Policy document, not a project |
| 4 | مصاريف الصيانة كل سنة | Handover > The annual service charge, or أسئلة المشترين | Arabic fee question, no price quoted |
| 5 | is the club membership included | Buyer FAQ > The unit and the project, and Zahra Park > Service charge | Two sources, one answer |
| 6 | عندكم عيادة للايجار في التسعين | ملخصات المشاريع > دلتا ستون, and Delta Stone > Who it suits | Commercial unit type in Arabic |
| 7 | فيلا في زايد الجديدة | ملخصات المشاريع > وستلاين, and Westline Gardens > Overview | Villa query, New Zayed |
| 8 | schools near the compound | New Cairo area guide > What buyers get / What to check | Area guide, not a brochure |
| 9 | what happens if delivery is late | Buyer FAQ and Buying process > Late delivery | Process question, contract boundary |
| 10 | مقدم ولا تقسيط | Buying process > Payment methods, then the plan sheet | The document explains, the plan table prices |
| 11 | ready to move apartments in Sheikh Zayed | Zahra One > Overview | Ready stock surfaces above off-plan |
| 12 | do you charge the buyer a commission | Buyer FAQ > The buying process, and Buying process > Commission | Commercial terms |
| 13 | can foreigners buy property in Egypt | Buyer FAQ > The buying process | Legal-adjacent question, kept factual |
| 14 | office space for a small company | Delta Stone > Who it suits | Commercial use case |
| 15 | maintenance deposit refund | Handover > The maintenance deposit | Fee mechanics without numbers |
| 16 | سعر المتر في الشيخ زايد | Sheikh Zayed area guide > New Zayed / comparison | Price question answered with positioning, not a number |
| 17 | 3ayez sha2a fel tagamoa | New Cairo area guide > Fifth Settlement | Arabizi query |
| 18 | what is included in the service charge | Zahra Park or Westline > Service charge and fees | Per-project service charge |
| 19 | هل فيه نادي في المشروع | أسئلة المشترين > الوحدة والمشروع | Arabic club question, three projects compared |
| 20 | أوراق الحجز والتوقيع | أسئلة المشترين > الشراء والأوراق | Arabic documents question |
| 21 | what is the difference between Beit Al Watan and the Fifth Settlement | New Cairo area guide > Sub-areas | Comparison inside one document |
| 22 | كم مدة التسليم في وستلاين | ملخصات المشاريع > وستلاين, and Westline > Delivery and phases | Arabic delivery question |
| 23 | الكاش في خصم؟ | Buyer FAQ > Price and payment | Cash discount, no number promised |
| 24 | what is the price of a two bedroom | Should return the project guide's "Prices and availability" section, which sends the reader to live inventory | The documents never carry a price |

## What a good result looks like

The result card shows the source document, the section, the language and whether a price was removed. Two things should always be true:

- The text is relevant to the question, not a keyword coincidence.
- No price appears in the retrieved text. If a chunk says "price omitted", the document had a price in it and the app removed it on purpose. The demo documents are written without prices so that should not happen here.

## If a query returns nothing

Check the document's chunk count on the Knowledge page first. Zero chunks means the upload did not extract text. Then check the embedding count in the page header: if it is lower than the chunk count, the OpenAI key was not set when the documents were indexed, and Reindex will fix it after the key is saved.
