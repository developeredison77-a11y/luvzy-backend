import { router } from '@inertiajs/react';
import { ChevronLeft, ChevronRight, ChevronsLeft, ChevronsRight } from 'lucide-react';

type PaginationData = {
    from: number | null;
    to: number | null;
    total: number;
    per_page?: number;
    current_page?: number;
    last_page?: number;
};

type Props = {
    pagination: PaginationData;
    /** Page size the server uses when `per_page` is absent from the URL (10 for most tables). */
    defaultPerPage?: number;
    /** Query keys, for a second paginated table on one page (for example `ratings_page`). */
    pageParam?: string;
    perPageParam?: string;
    /** Accessible name of the page navigation, unique when a page has two tables. */
    label?: string;
    /** Page sizes offered in the selector; must match what the server accepts. */
    pageSizes?: number[];
};

export default function AdminTablePagination({ pagination, defaultPerPage = 10, pageParam = 'page', perPageParam = 'per_page', label = 'Table pages', pageSizes = [10, 25, 50, 100] }: Props) {
    const pageSize = Number(pagination.per_page ?? defaultPerPage);
    const currentPage = pagination.current_page ?? (pagination.from ? Math.floor((pagination.from - 1) / pageSize) + 1 : 1);
    const totalPages = pagination.last_page ?? Math.max(1, Math.ceil(pagination.total / pageSize));

    const navigate = (page: number, perPage = pageSize) => {
        const params = new URLSearchParams(window.location.search);
        if (perPage !== defaultPerPage) params.set(perPageParam, String(perPage));
        else params.delete(perPageParam);
        if (page > 1) params.set(pageParam, String(page));
        else params.delete(pageParam);

        router.get(window.location.pathname, Object.fromEntries(params.entries()), {
            preserveScroll: true,
            preserveState: true,
            replace: true,
        });
    };

    const buttonClass = 'grid size-10 place-items-center rounded-xl border border-[#e5e0f2] bg-white text-[#776b91] transition hover:border-violet-200 hover:bg-violet-50 hover:text-violet-700 disabled:cursor-not-allowed disabled:opacity-40 disabled:hover:border-[#e5e0f2] disabled:hover:bg-white disabled:hover:text-[#776b91]';

    return <footer className="admin-table-pagination flex flex-wrap items-center justify-between gap-4 border-t border-slate-100 px-5 py-4 text-sm text-slate-500">
        <p>Showing <span className="font-semibold tabular-nums text-slate-700">{pagination.from ?? 0}–{pagination.to ?? 0}</span> of <span className="font-semibold tabular-nums text-slate-700">{pagination.total.toLocaleString('en-IN')}</span></p>
        <div className="flex flex-wrap items-center justify-end gap-4">
            <label className="flex items-center gap-3 whitespace-nowrap">Rows per page
                <select aria-label="Rows per page" value={pageSize} onChange={(event) => navigate(1, Number(event.target.value))} className="h-11 min-w-[76px] rounded-xl border border-[#e5e0f2] bg-white px-3 text-sm text-slate-700 shadow-sm outline-none focus:border-violet-300 focus:ring-4 focus:ring-violet-100">
                    {pageSizes.map((size) => <option key={size} value={size}>{size}</option>)}
                </select>
            </label>
            <div className="flex items-center gap-2">
                <span className="whitespace-nowrap">Page</span>
                <span aria-current="page" className="grid h-11 min-w-[60px] place-items-center rounded-xl border border-[#e5e0f2] bg-white px-3 font-medium tabular-nums text-slate-700 shadow-sm">{currentPage}</span>
                <span className="whitespace-nowrap">of {totalPages}</span>
            </div>
            <nav aria-label={label} className="flex items-center gap-2">
                <button type="button" aria-label="First page" title="First page" disabled={currentPage <= 1} onClick={() => navigate(1)} className={buttonClass}><ChevronsLeft aria-hidden="true" className="size-4" /></button>
                <button type="button" aria-label="Previous page" title="Previous page" disabled={currentPage <= 1} onClick={() => navigate(currentPage - 1)} className={buttonClass}><ChevronLeft aria-hidden="true" className="size-4" /></button>
                <button type="button" aria-label="Next page" title="Next page" disabled={currentPage >= totalPages} onClick={() => navigate(currentPage + 1)} className={buttonClass}><ChevronRight aria-hidden="true" className="size-4" /></button>
                <button type="button" aria-label="Last page" title="Last page" disabled={currentPage >= totalPages} onClick={() => navigate(totalPages)} className={buttonClass}><ChevronsRight aria-hidden="true" className="size-4" /></button>
            </nav>
        </div>
    </footer>;
}
