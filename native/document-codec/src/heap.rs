use std::alloc::{GlobalAlloc, Layout, System};
use std::ptr;
use std::sync::atomic::{AtomicUsize, Ordering};

pub(crate) struct BoundedHeap;
static ALLOCATED: AtomicUsize = AtomicUsize::new(0);
const LIMIT: usize = 256 * 1024 * 1024;

// The helper exits on an allocation failure. This also bounds lengths supplied
// by the document decoder before any allocation reaches the system allocator.
unsafe impl GlobalAlloc for BoundedHeap {
    unsafe fn alloc(&self, layout: Layout) -> *mut u8 {
        let mut used = ALLOCATED.load(Ordering::Relaxed);
        loop {
            let Some(total) = used
                .checked_add(layout.size())
                .filter(|size| *size <= LIMIT)
            else {
                return ptr::null_mut();
            };
            match ALLOCATED.compare_exchange_weak(used, total, Ordering::Relaxed, Ordering::Relaxed)
            {
                Ok(_) => break,
                Err(current) => used = current,
            }
        }
        let allocation = unsafe { System.alloc(layout) };
        if allocation.is_null() {
            ALLOCATED.fetch_sub(layout.size(), Ordering::Relaxed);
        }
        allocation
    }

    unsafe fn dealloc(&self, ptr: *mut u8, layout: Layout) {
        unsafe { System.dealloc(ptr, layout) };
        ALLOCATED.fetch_sub(layout.size(), Ordering::Relaxed);
    }
}
