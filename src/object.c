/*****************************************************************************
 * OBJECT.C
 *****************************************************************************/

#include "config.h"
#include <stdint.h>
#include <gem.h>
#include <object.h>
#include <ro_mem.h>
#include "rsc.h"

/*** ---------------------------------------------------------------------- ***/

/* Find the parent object of	*/
/* by traversing right until	*/
/* we find nodes whose NEXT     */
/* and TAIL links point to		*/
/* each other.					*/
_WORD Objc_Get_Parent(const OBJECT *tree, _WORD obj)
{
	_WORD pobj;

	if (obj == NIL)
		return NIL;
	pobj = tree[obj].ob_next;
	while (pobj != NIL && tree[pobj].ob_tail != obj)
	{
		obj = pobj;
		pobj = tree[obj].ob_next;
	}
	return pobj;
}

/*** ---------------------------------------------------------------------- ***/

_WORD Objc_Get_Parent_Root(const OBJECT *tree, _WORD obj)
{
	_WORD root = Objc_Get_Parent(tree, obj);

	if (root < ROOT)
		return ROOT;
	return root;
}

/*** ---------------------------------------------------------------------- ***/

void Objc_Offset(const OBJECT *tree, _WORD idx, _WORD *xp, _WORD *yp)
{
	_WORD x = 0, y = 0;

	do
	{
		x += tree[idx].ob_x;
		y += tree[idx].ob_y;
		idx = Objc_Get_Parent(tree, idx);
	} while (idx != NIL);
	*xp = x;
	*yp = y;
}

/*** ---------------------------------------------------------------------- ***/

void Objc_Xywh(const OBJECT *tree, _WORD idx, GRECT *gr)
{
	gr->g_w = tree[idx].ob_width;
	gr->g_h = tree[idx].ob_height;
	Objc_Offset(tree, idx, &gr->g_x, &gr->g_y);
}

/*** ---------------------------------------------------------------------- ***/

/*
 * calculate the number of objects in a sub-tree
 */
/*
 * A malformed/crafted tree can have an ob_head/ob_next chain that cycles
 * back on itself without ever reaching "start" again, or nests so deep
 * that plain recursion overflows the C stack (seen with real, unmodified
 * .rsc files such as desktop.rsc/qed.rsc, not just hostile ones). Bound
 * both the recursion depth and the number of siblings visited per level
 * so a bad chain returns a (wrong, but harmless) count instead of
 * crashing.
 */
#define OBJC_COUNT_MAX_DEPTH 2000
#define OBJC_COUNT_MAX_SIBLINGS 32000

/*
 * max_objects, when > 0, is the known size of the object pool "tree"
 * points into; a crafted/corrupted ob_head or ob_next can otherwise be
 * an index far outside that pool, turning a simple sibling/child walk
 * into an out-of-bounds read (seen in practice with real, unmodified
 * .rsc files, not just hostile ones).
 */
static _WORD objc_count_bounded(OBJECT *tree, _WORD start, int depth, _WORD max_objects)
{
	_WORD i, n;
	int siblings;

	n = 1;
	if (depth >= OBJC_COUNT_MAX_DEPTH)
		return n;
	if (start < 0 || (max_objects > 0 && start >= max_objects))
		return n;
	if (tree[start].ob_head != NIL)
	{
		siblings = 0;
		for (i = tree[start].ob_head; i != start && siblings < OBJC_COUNT_MAX_SIBLINGS; i = tree[i].ob_next, siblings++)
		{
			if (i < 0 || (max_objects > 0 && i >= max_objects))
				break;
			n += objc_count_bounded(tree, i, depth + 1, max_objects);
		}
	}
	return n;
}

_WORD Objc_Count(OBJECT *tree, _WORD start)
{
	return objc_count_bounded(tree, start, 0, 0);
}

/*
 * Objc_Count_Safe() is used on file data that was not created by this
 * program (an uploaded/downloaded .rsc). Real files have turned up whose
 * ob_head/ob_next form an actual cycle among in-bounds indices (not just
 * a bounds violation); with plain recursion that makes every node on the
 * cycle re-explore the whole cycle again through each of its siblings,
 * which is exponential, not just deep -- objc_count_bounded() alone can
 * take an unbounded amount of time on such a file even though it can no
 * longer crash. Do an explicit, iterative walk instead, marking each
 * object visited at most once, so the whole traversal is bounded by
 * O(max_objects^2) regardless of how the ob_head/ob_next graph is wired.
 */
_WORD Objc_Count_Safe(OBJECT *tree, _WORD start, _WORD max_objects)
{
	_WORD *pending;
	unsigned char *visited;
	_WORD n;
	int sp;

	if (max_objects <= 0)
		return objc_count_bounded(tree, start, 0, 0);
	if (start < 0 || start >= max_objects)
		return 0;

	pending = g_new(_WORD, max_objects);
	visited = g_new0(unsigned char, max_objects);
	sp = 0;
	n = 0;
	pending[sp++] = start;
	visited[start] = 1;
	while (sp > 0)
	{
		_WORD cur = pending[--sp];
		_WORD i;
		int siblings;

		n++;
		if (tree[cur].ob_head != NIL)
		{
			siblings = 0;
			for (i = tree[cur].ob_head; i != cur && siblings < max_objects; i = tree[i].ob_next, siblings++)
			{
				if (i < 0 || i >= max_objects)
					break;
				if (!visited[i])
				{
					visited[i] = 1;
					pending[sp++] = i;
				}
			}
		}
	}
	g_free(pending);
	g_free(visited);
	return n;
}

/*** ---------------------------------------------------------------------- ***/

/*
 * delete a subtree from a tree
 * returns the number of deleted objects
 */
_WORD Objc_Delete(OBJECT *tree, _WORD idx)
{
	_WORD n, pn;
	_WORD i;
	_WORD parent;

	pn = Objc_Count(tree, idx);
	/* if this was the root, don't do anything at all */
	if (idx == ROOT)
		return pn;
	n = Objc_Count(tree, ROOT);
	parent = Objc_Get_Parent(tree, idx);
	if (parent == NIL)
		return pn;				/* this shouldn't happen */
	DelObjFlags(tree, n - 1, OF_LASTOB);
	if (tree[parent].ob_head == tree[parent].ob_tail)
	{
		/*
		 * deleted the only child
		 */
		tree[parent].ob_head = NIL;
		tree[parent].ob_tail = NIL;
	} else
	{
		i = tree[parent].ob_head;
		if (idx == i)
		{
			tree[parent].ob_head = tree[idx].ob_next;
		} else
		{
			while (tree[i].ob_next != idx)
				i = tree[i].ob_next;
		}
		tree[i].ob_next = tree[idx].ob_next;
		while (tree[i].ob_next != parent)
			i = tree[i].ob_next;
		tree[parent].ob_tail = i;
	}
	n -= pn;
	for (i = idx; i != n; i++)
	{
		tree[i] = tree[i + pn];
	}
	idx += pn;
	for (i = 0; i != n; i++)
	{
		if (tree[i].ob_next != NIL && tree[i].ob_next >= idx)
			tree[i].ob_next -= pn;
		if (tree[i].ob_head != NIL && tree[i].ob_head >= idx)
			tree[i].ob_head -= pn;
		if (tree[i].ob_tail != NIL && tree[i].ob_tail >= idx)
			tree[i].ob_tail -= pn;
	}
	SetObjFlags(tree, n - 1, OF_LASTOB);
	return pn;
}

/*** ---------------------------------------------------------------------- ***/

/*
 * disconnect a subtree from a tree,
 * but leave the rest alone
 */
void Objc_Unlink(OBJECT *tree, _WORD idx)
{
	_WORD i;
	_WORD parent;

	/* if this was the root, don't do anything at all */
	if (idx == ROOT)
		return;
	parent = Objc_Get_Parent(tree, idx);
	if (parent == NIL)
		return;             /* this shouldn't happen */
	if (tree[parent].ob_head == tree[parent].ob_tail)
	{
		/*
		 * deleted the only child
		 */
		tree[parent].ob_head = NIL;
		tree[parent].ob_tail = NIL;
	} else
	{
		i = tree[parent].ob_head;
		if (idx == i)
		{
			tree[parent].ob_head = tree[idx].ob_next;
		} else
		{
			while (tree[i].ob_next != idx)
				i = tree[i].ob_next;
		}
		tree[i].ob_next = tree[idx].ob_next;
		while (tree[i].ob_next != parent)
			i = tree[i].ob_next;
		tree[parent].ob_tail = i;
	}
}

/*** ---------------------------------------------------------------------- ***/

/*
 * connect a new object to the tree
 */
_WORD Objc_Add(OBJECT *tree, _WORD parent, _WORD idx)
{
	_WORD tail;

	if ((tail = tree[parent].ob_tail) != NIL)
		tree[tail].ob_next = idx;
	else
		tree[parent].ob_head = idx;
	tree[parent].ob_tail = idx;
	tree[idx].ob_next = parent;
	return 1;
}

/*** ---------------------------------------------------------------------- ***/

_LONG bitblk_datasize(BITBLK *bit)
{
	return (_ULONG)((bit->bi_wb + 1) & ~1) * (_ULONG)bit->bi_hl;
}

/*** ---------------------------------------------------------------------- ***/

_LONG iconblk_masksize(ICONBLK *icon)
{
	return (_ULONG)((icon->ib_wicon + 15) >> 4) * 2l * (_ULONG)icon->ib_hicon;
}

