# Phase 2 setup: Instagram, Facebook aur YouTube par auto-post

Yeh guide owner ke liye hai. Ek-ek step karo, jaldi nahi hai. Koi password kahin type nahi karna hai.

## 1. Kya milega (What you get)

- Jab aap approval mail ya page par **APPROVE** dabate ho, tabhi content Instagram, Facebook Page aur YouTube par post hota hai.
- APPROVE ke bina kuch bhi post nahi hota. Ek hi approved version dobara post nahi hota.
- Connect sirf official OAuth se hota hai: aap Facebook / Google ke apne page par "Allow" dabate ho. Hum aapka password kabhi nahi maangte, aur hamare paas aata bhi nahi.
- Jis format ke liye official API nahi hai, woh "Post by hand" ban jata hai: aap file download karke caption copy karke khud post karte ho.

## 2. Shuru karne se pehle: Instagram Business ya Creator hona chahiye

Instagram account **Business** ya **Creator** hona chahiye, aur aapke **Facebook Page** se linked hona chahiye. Personal account par auto-post nahi chalega.

Instagram app mein check karo:
1. Instagram app kholo, apni profile par jao.
2. Right upar teen lines (menu) dabao, phir **Settings and privacy**.
3. **Account type and tools** kholo. Wahan "Business" ya "Creator" likha dikhna chahiye. Agar "Personal" hai to **Switch to professional account** dabao.
4. Wapas Settings mein **Accounts Center** kholo. Wahan aapka Facebook Page / account linked dikhna chahiye. Nahi dikhe to "Add accounts" se jodo.

Meta Business Suite mein check karo:
1. business.facebook.com kholo aur sahi Page chuno.
2. Left side mein **Settings** (gear) dabao.
3. **Business assets** ya **Accounts** mein **Instagram accounts** kholo. Aapka Instagram wahan listed hona chahiye.
4. Nahi hai to **Add** dabao aur Instagram se login karke jodo.

Yeh link galat ho to Settings mein "no Instagram account linked" dikhega.

## 3. Meta App banao (Facebook + Instagram ke liye)

Meta ke menu kabhi-kabhi badal jaate hain, isliye naam thode alag dikh sakte hain. Matlab wahi rahega.

1. developers.facebook.com kholo aur apne Facebook account se login karo.
2. **My Apps** > **Create App** dabao.
3. App type mein **Business** chuno. (Yeh type Facebook Login for Business aur Instagram content publishing ko support karta hai.)
4. App ka naam likho (jaise "Sunny Marketing") aur **Create app** dabao.
5. App dashboard mein **Add product** (ya "Use cases") par jao.
6. **Facebook Login for Business** (ya Facebook Login) add karo.
7. **Instagram** ka product / use case bhi add karo (Instagram Graph API, content publishing).
8. Facebook Login ki settings kholo. **Valid OAuth Redirect URIs** mein bilkul yeh daalo, ek bhi akshar alag nahi:
   `https://thesunny.in/api/mkt/oauth/meta/callback`
9. **Save** karo.
10. Left menu mein **App settings** > **Basic** kholo.
11. **App Domains** mein likho: `thesunny.in`
12. **Privacy Policy URL** mein likho: `https://thesunny.in/privacy.html` (yeh page site par pehle se hai).
13. **Data Deletion** ke liye URL ya instructions chahiye. Ek chhota page banao ya privacy page par "data delete karwane ke liye mail karo" likho, aur uska URL daalo. Abhi site par alag deletion page nahi hai, isliye yeh aapko khud tay karna hoga.
14. **App ID** copy karo. **App Secret** ke saamne **Show** dabao aur copy karo.
15. Marketing dashboard kholo: **Settings** > **Connections** card.
16. **Meta App ID** field mein App ID paste karo. **App Secret (write-only)** field mein secret paste karo.
17. **Save** dabao (ya seedha Connect dabao, woh bhi save kar deta hai).
18. **Connect Facebook / Instagram** button dabao.
19. Facebook ka page khulega. Apna Page aur Instagram account select karke **Allow** dabao.
20. Dashboard par wapas aaoge. "Connected" chip aur Page ka naam dikhna chahiye. Instagram ke saath "@username" bhi dikhna chahiye.
21. Agar aapke paas ek se zyada Page hain, to **Page to post to** dropdown se sahi Page chuno aur **Use this Page** dabao.

### Development mode aur Live mode (zaroori)

- Naya app **Development mode** mein hota hai. Is mode mein posting sirf app ke apne admin / developer / tester accounts ke liye chalti hai. Aap khud admin ho, isliye aapke apne Page aur Instagram par kaam karna chahiye.
- Dev mode mein Meta kuch endpoints mana kar sakta hai (jaise Stories ya Reels ke kuch formats). Aisa hua to woh piece "Post by hand" ban jayega. Yeh normal hai, error nahi.
- Meta kabhi-kabhi review maangta hai. `pages_manage_posts` aur `instagram_content_publish` permissions ke liye **Advanced access** ya **App Review** lagna pad sakta hai. Yeh Meta ka faisla hai, hum pehle se pakka nahi bata sakte. Jab tak review nahi chahiye, kuch mat karo. Agar Meta mana kare to App Dashboard mein **App Review** > **Permissions and Features** mein dekho.
- Dashboard **Connect** dabane par yeh permissions maangta hai: pages_show_list, pages_read_engagement, pages_manage_posts, instagram_basic, instagram_content_publish, business_management.
- App ko **Live** mode par karna ho to upar app dashboard mein toggle hota hai. Live karne ke liye privacy policy URL aur app icon jaise fields bharne padte hain.

## 4. Google / YouTube setup

1. console.cloud.google.com kholo, apne Google account se login karo (wahi account jis par YouTube channel hai).
2. Upar project selector dabao > **New Project**. Naam likho (jaise "Sunny Marketing") > **Create**.
3. **APIs and Services** > **Library** kholo. "YouTube Data API v3" search karo > **Enable** dabao.
4. **APIs and Services** > **OAuth consent screen** kholo (naye console mein yeh "Google Auth Platform" ke andar hota hai).
5. User type **External** chuno > **Create**.
6. App name, support email aur developer contact bharo. (Apna mail dalo, yahan nahi likha.)
7. **Scopes** step mein **Add or remove scopes** dabao aur yeh do scopes daalo:
   - `https://www.googleapis.com/auth/youtube.upload`
   - `https://www.googleapis.com/auth/youtube.readonly`
8. **Save and continue** dabate jao.
9. **Publishing status** mein **Publish app** dabao, taaki status **In production** ho jaye.

**Yeh kyun zaroori hai:** agar status **Testing** rahega to Google refresh token sirf 7 din mein khatam kar deta hai. Phir 7 din baad connection toot jayega aur posting ruk jayegi. **In production** karne par token lamba chalta hai. Unverified app ki warning aayegi, woh theek hai (Advanced > "Go to ... (unsafe)" dabana padega, kyunki yeh aapka apna app hai).

10. **APIs and Services** > **Credentials** > **Create credentials** > **OAuth client ID**.
11. Application type: **Web application**.
12. **Authorized redirect URIs** mein bilkul yeh daalo:
    `https://thesunny.in/api/mkt/oauth/google/callback`
13. **Create** dabao. **Client ID** aur **Client secret** copy karo.
14. Dashboard > **Settings** > **Connections** > **YouTube** section kholo.
15. **Google client ID** field mein Client ID paste karo. **Client secret (write-only)** field mein secret paste karo.
16. **Connect YouTube** button dabao.
17. Google page par apna channel wala account chuno aur **Allow** dabao.
18. Dashboard par wapas aake "Connected" aur channel ka naam dikhna chahiye.

### YouTube video Private kyun ho sakti hai

Jab tak Google aapke project ka **audit** pass nahi karta, tab tak YouTube API se upload hui videos zabardasti **Private** ho sakti hain. Aisa hone par:
- Posted mail mein aur dashboard mein saaf likha hoga: "YouTube kept this private until Google's audit; publish it in YouTube Studio".
- Aap studio.youtube.com kholo, **Content** mein woh video chuno, **Visibility** ko **Public** karo, **Save** dabao.
- Audit ke liye Google ko apply kar sakte ho (optional). Pass hone par videos seedhi Public ho sakti hain.

`yt_privacy` setting (public / unlisted / private) server mein hai, lekin abhi dashboard ke Settings mein iska koi field nahi hai. Isse badalna ho to developer / operator se kaho. Default `public` hai (jo audit se pehle Google private kar sakta hai).

## 5. Content sources aur My Data

**Settings** > **Content sources** mein teen checkbox hain. Yeh batate hain ki agent campaign banate waqt kya padh sakta hai:

- **Website**: thesunny.in ke pages. Facts yahin se aate hain.
- **Old posts (style only)**: aapke purane Instagram / Facebook / YouTube posts. Inse sirf likhne ka style seekha jata hai. Unke **prices aur offers chhupa diye jaate hain**, taaki purana offer galti se naye post mein na aa jaye.
- **My Data**: jo aap khud daalte ho (notes, PDF, images).

Ek command mail ek campaign ke liye inhe kam kar sakti hai. **Save settings** dabana mat bhoolo.

**My Data** tab:
1. **Add a note** mein **Title** aur **Note** (4000 akshar tak) likho. Jaise: "Diwali offer: GST Bill 20% off".
2. **Valid until (optional, IST)** mein aakhri tareekh daalo. Us tareekh ke baad note "(expired)" ho jata hai aur use nahi hota. Tareekh khaali chhodo to note hamesha chalega.
3. **Active** tick rakho. **Save note** dabao.
4. **Files** mein image (JPG, PNG, WebP) ya PDF choose karo, 10 MB tak. **Upload** dabao.
5. Notes aur PDF ka text facts ki tarah use hota hai. Images private rehti hain; jab koi piece use karta hai tab hi campaign mein copy hoti hain.
6. Galat cheez ho to **Delete…** dabao.

Approval mail mein ek **Sources** line aati hai, jisse pata chalta hai content kahan se bana.

## 6. Mail aur status ka matlab

Posting ke baad aapko ek summary mail milti hai.

- **Posted**: sab jagah post ho gaya. Links mail mein hain.
- **Partly posted**: kuch jagah hua, kuch jagah nahi. Dashboard mein dekho kaun sa row fail hua.
- **Not posted**: kahin bhi post nahi hua. Reason dashboard mein likha hoga.
- **Check before Retry**: worker ko pakka nahi pata ki post live gaya ya nahi (timeout ya beech mein ruk gaya). **Pehle apna Instagram / Facebook / YouTube kholke dekho.** Agar post wahan hai to Retry **mat** dabao. Nahi hai to Retry dabao.
- **Posted, but status not saved: do NOT Retry**: post live ho chuka hai, bas dashboard mein status save nahi hua. Dashboard mein likha aata hai "Posted (status not saved): do not Retry". Retry dabaoge to double post hoga. Kuch mat karo.
- **Post by hand**: is format ke liye official API nahi mili (ya dev mode mein Meta ne mana kiya). **Download** se file lo, **Copy caption** dabao, aur app mein khud post karo.
- **Not connected** (Skipped, "Connect the account in Settings first"): us platform ka account connected nahi tha. Settings mein Connect karo, phir us row par **Retry** dabao.
- **Waiting to post** wale row ko **Cancel** kar sakte ho, agar nahi chahiye.
- **⚠ Check this**: approval mail mein yeh flag aata hai agar content mein koi cheez (jaise price, tareekh, number) aapki website ya My Data mein nahi mili. Approve karne se pehle woh line dhyan se dekho, ya My Data mein sahi note daalo.
- **Reconnect mail**: agar Facebook ya Google ka token expire / revoke ho gaya to mail aati hai: "Reconnect it in the marketing dashboard under Settings, then press Retry on the failed posts". Yeh mail ek platform ke liye din mein ek baar se zyada nahi aati. Settings mein dobara Connect dabao, phir fail hue posts par Retry.

## 7. Dikkat aaye to (Troubleshooting)

Connect ke baad dashboard par jo message dikhta hai, uska matlab:

- **"The connect link expired or was already used. Please try again."** (bad_state): connect ka link 10 minute mein expire hota hai, aur ek hi baar chalta hai. Dashboard mein login rehkar dobara Connect dabao. Back button se purana page mat kholo.
- **"Save the App ID / Client ID and secret first, then connect."** (no_credentials): ID ya secret Settings mein save nahi hai. Dono fields bharo, Save dabao, phir Connect.
- **"The provider did not accept the login. Check the App ID and secret, then try again."** (exchange_failed): ID ya secret galat hai, ya redirect URI app mein bilkul same nahi hai. Dono check karo (aage ya peeche space ya `/` na ho). Secret dobara paste karke Save karo.
- **"No Facebook Page was found on that account."** (no_pages): jis Facebook account se allow kiya uske paas koi Page nahi (ya Allow ke time Page select nahi kiya). Dobara Connect karo aur Page tick karo.
- **"Google did not give a refresh token. Remove this app's access in your Google account and connect again."** (no_refresh_token): myaccount.google.com > **Security** > **Third-party apps with account access** mein is app ka access hatao, phir Connect YouTube dobara dabao.
- **"No YouTube channel was found on that Google account."** (no_channel): us Google account par YouTube channel nahi hai. Channel banao ya channel wala account chuno.
- **"You cancelled the connection, or the provider refused it."** (denied): aapne Cancel dabaya, ya Meta / Google ne mana kar diya (jaise Dev mode mein aap admin nahi ho, ya app test users mein nahi). Dobara try karo aur "Allow" dabao.
- **"Please sign in to the dashboard first, then connect again."** (login): dashboard par login nahi the. Pehle login karo, phir Connect.
- **Instagram "no Instagram account linked"**: section 2 dekho. Instagram ko Business / Creator banao aur Page se jodo, phir Disconnect karke dobara Connect karo.
- **YouTube connection 7 din baad toot gaya**: OAuth consent screen "Testing" mein tha. Use **In production** karo (section 4), phir dobara Connect karo.

Last error Connections card mein laal text mein dikhta hai ("Last error: ...").

## 8. Suraksha (Safety notes)

- **App Secret** aur **Google client secret** kisi ko mail, WhatsApp ya chat mein mat bhejo. Dashboard ke "write-only" fields mein hi daalo. Ek baar save hone ke baad woh dobara dikhte nahi.
- Agar secret galti se kisi ko chala gaya, to Meta / Google console mein naya secret banao, purana delete karo, aur Settings mein naya daalo.
- **Disconnect…** dabane par us platform par aage koi post nahi hoga, jab tak aap dobara Connect na karo. Tokens hata diye jaate hain.
- Nothing posts without APPROVE. Shak ho to Disconnect kar do.
- Test post chahiye to pehle ek chhota campaign banao, approve karo, aur baad mein test posts khud delete kar do.
