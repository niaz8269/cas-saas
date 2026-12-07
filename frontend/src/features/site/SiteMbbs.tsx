import { useQuery } from "@tanstack/react-query"
import { useTranslation } from "react-i18next"
import { Link } from "react-router-dom"

import { Skeleton } from "@/components/ui/skeleton"
import { getMbbsGuide, getSiteUniversities, type MbbsGuideSection } from "@/features/site/api"
import { SitePageHeader, SiteSection, UniCard } from "@/features/site/components"
import { HEADER_IMAGES } from "@/features/site/headerImages"
import { useSeo } from "@/lib/seo"

function Sections({ sections }: { sections: MbbsGuideSection[] }) {
  return (
    <article className="max-w-3xl space-y-4 text-sm leading-relaxed text-foreground/90">
      {sections.map((s) => (
        <section key={s.h} className="space-y-3">
          <h2 className="pt-2 text-lg font-semibold text-cas-navy">{s.h}</h2>
          {s.p?.map((para) => <p key={para}>{para}</p>)}
          {s.ul && <ul className="list-disc space-y-1.5 pl-5">{s.ul.map((i) => <li key={i}>{i}</li>)}</ul>}
        </section>
      ))}
    </article>
  )
}

/**
 * MBBS in China: the full guide. The written sections and the fee table come from the server, which fills the
 * numbers from the live catalog; the approved universities are shown as cards.
 */
export default function SiteMbbs() {
  const { t } = useTranslation()
  const { data, isPending } = useQuery({ queryKey: ["site-mbbs"], queryFn: () => getSiteUniversities({ moe: true, perPage: 50 }) })
  const { data: guideData } = useQuery({ queryKey: ["site-mbbs-guide"], queryFn: getMbbsGuide })
  const unis = data?.data ?? []
  const guide = guideData?.data
  const faq = t("mbbs.faq", { returnObjects: true }) as { q: string; a: string }[]
  const priced = guide?.universities.filter((u) => u.tuition !== null) ?? []
  const unpriced = guide?.universities.filter((u) => u.tuition === null) ?? []
  const byName = [...(guide?.universities ?? [])].sort((x, y) => x.name.localeCompare(y.name))
  const place = (u: { city: string | null; province: string | null }) => [...new Set([u.city, u.province].filter(Boolean))].join(", ")

  useSeo({
    title: t("mbbs.seoTitle"),
    description: t("mbbs.seoDescription"),
    canonicalPath: "/site/mbbs-in-china",
    jsonLd: { "@context": "https://schema.org", "@type": "FAQPage", mainEntity: faq.map((f) => ({ "@type": "Question", name: f.q, acceptedAnswer: { "@type": "Answer", text: f.a } })) },
  })

  return (
    <div className="space-y-10">
      <SitePageHeader eyebrow={t("mbbs.eyebrow")} title={t("mbbs.title")} subtitle={t("mbbs.subtitle")} image={HEADER_IMAGES.programs} />

      {guide ? (
        <>
          <p className="max-w-3xl rounded-sm border-l-4 border-cas-navy bg-cas-navy-50 p-4 text-sm font-medium leading-relaxed text-foreground">{guide.intro}</p>
          <Sections sections={guide.before} />
        </>
      ) : (
        <article className="max-w-3xl space-y-4 text-sm leading-relaxed text-foreground/90">
          <h2 className="text-lg font-semibold text-cas-navy">{t("mbbs.howTitle")}</h2>
          <p>{t("mbbs.how1")}</p>
        </article>
      )}

      <SiteSection title={t("mbbs.listTitle", { count: unis.length })} subtitle={t("mbbs.listSubtitle")}>
        {isPending ? <Skeleton className="h-64 w-full" /> : (
          <div className="grid gap-6 sm:grid-cols-2 lg:grid-cols-3">{unis.map((u) => <UniCard key={u.id} u={u} />)}</div>
        )}
      </SiteSection>

      {guide && (
        <>
          <section className="max-w-3xl space-y-3 text-sm leading-relaxed text-foreground/90">
            <h2 className="text-lg font-semibold text-cas-navy">{guide.fees.h}</h2>
            {guide.fees.p.map((para) => <p key={para}>{para}</p>)}
            {priced.length > 0 && (
              <div className="overflow-x-auto rounded-sm border bg-card shadow-sm">
                <table className="w-full text-left text-sm">
                  <thead className="bg-muted/60 text-xs uppercase tracking-wide text-muted-foreground">
                    <tr>
                      <th scope="col" className="px-4 py-2.5 font-semibold">University</th>
                      <th scope="col" className="px-4 py-2.5 font-semibold">City</th>
                      <th scope="col" className="px-4 py-2.5 text-right font-semibold">Tuition per year (CNY)</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y">
                    {priced.map((u) => (
                      <tr key={u.slug} className="hover:bg-cas-navy-50/50">
                        <td className="px-4 py-2.5"><Link to={`/site/universities/${u.slug}`} className="font-medium text-cas-navy hover:underline">{u.name}</Link></td>
                        <td className="px-4 py-2.5 text-muted-foreground">{place(u)}</td>
                        <td className="px-4 py-2.5 text-right tabular-nums">{u.tuition?.toLocaleString("en-US")}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
            {guide.fees.unpriced && <p>{guide.fees.unpriced}</p>}
            {unpriced.length > 0 && priced.length > 0 && (
              <ul className="grid list-disc gap-x-8 gap-y-1.5 pl-5 sm:grid-cols-2">
                {unpriced.map((u) => (
                  <li key={u.slug}><Link to={`/site/universities/${u.slug}`} className="text-cas-navy hover:underline">{u.name}</Link>{place(u) ? `, ${place(u)}` : ""}</li>
                ))}
              </ul>
            )}
          </section>

          {guide.deadlines.items.length > 0 && (
            <section className="max-w-3xl space-y-3 text-sm leading-relaxed text-foreground/90">
              <h2 className="text-lg font-semibold text-cas-navy">{guide.deadlines.h}</h2>
              {guide.deadlines.p.map((para) => <p key={para}>{para}</p>)}
              <ul className="list-disc space-y-1.5 pl-5">
                {guide.deadlines.items.map((d) => (
                  <li key={d.slug + d.intake}><Link to={`/site/universities/${d.slug}`} className="text-cas-navy hover:underline">{d.name}</Link>: {d.intake}, closes {d.date}</li>
                ))}
              </ul>
            </section>
          )}

          <Sections sections={guide.after} />

          <section className="max-w-3xl space-y-3 text-sm leading-relaxed text-foreground/90">
            <h2 className="text-lg font-semibold text-cas-navy">{guide.profiles.h}</h2>
            {guide.profiles.p.map((para) => <p key={para}>{para}</p>)}
            {byName.map((u) => (
              <div key={u.slug}>
                <h3 className="font-semibold"><Link to={`/site/universities/${u.slug}`} className="text-cas-navy hover:underline">{u.name} MBBS</Link></h3>
                <p className="mt-1">{u.profile}</p>
              </div>
            ))}
          </section>
        </>
      )}

      <article className="max-w-3xl space-y-3 text-sm leading-relaxed text-foreground/90">
        <h2 className="text-lg font-semibold text-cas-navy">{t("mbbs.faqTitle")}</h2>
        {[...faq, ...(guide?.faq ?? [])].map((f) => (
          <div key={f.q}>
            <h3 className="font-semibold text-foreground">{f.q}</h3>
            <p className="mt-1">{f.a}</p>
          </div>
        ))}
      </article>

      {guide && guide.links.length > 0 && (
        <section className="max-w-3xl">
          <h2 className="text-lg font-semibold text-cas-navy">More MBBS in China guides</h2>
          <ul className="mt-3 list-disc space-y-1.5 pl-5 text-sm">
            {guide.links.map((l) => <li key={l.path}><Link to={l.path} className="text-cas-navy hover:underline">{l.title}</Link></li>)}
          </ul>
          {guide.updated && <p className="mt-4 text-xs text-muted-foreground">Last reviewed {guide.updated}. Fees and dates change each year: confirm them on the university page before you apply.</p>}
        </section>
      )}

      <div className="flex flex-wrap items-center justify-between gap-4 rounded-sm bg-cas-navy p-6 text-white">
        <p className="text-sm font-medium">{t("mbbs.cta")}</p>
        <Link to="/site/study-plan" className="inline-flex h-10 items-center rounded-sm bg-cas-red px-5 text-sm font-semibold hover:bg-cas-red-600">{t("mbbs.ctaButton")}</Link>
      </div>
    </div>
  )
}
