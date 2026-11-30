export const STATUS_LABELS = {
  pending: 'Chưa kiểm tra',
  passed: 'Đạt',
  failed: 'Không đạt',
  not_applicable: 'Chưa phát sinh nghiệp vụ',
  // Ý kiến xử lý sai lệch lịch sử (V7-B)
  agreed: 'Đồng ý phương án',
  disagreed: 'Không đồng ý',
  discuss: 'Cần trao đổi thêm',
}

export const STATUS_COLORS = {
  pending: 'gray', passed: 'green', failed: 'red', not_applicable: 'blue',
  agreed: 'green', disagreed: 'red', discuss: 'yellow',
}

/** Trạng thái bắt buộc ghi ý kiến (khớp HelpAcceptanceResult::COMMENT_REQUIRED). */
export const COMMENT_REQUIRED = ['failed', 'disagreed', 'discuss']

export const DECISION_LABELS = {
  approved: 'Đồng ý nghiệm thu',
  conditional: 'Nghiệm thu có điều kiện',
  rejected: 'Chưa đồng ý',
}

export const DECISION_COLORS = { approved: 'green', conditional: 'yellow', rejected: 'red' }

export function percent(p) {
  return p?.total ? Math.round((p.done / p.total) * 100) : 0
}
