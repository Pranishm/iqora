-- ============================================================================
--  IQORA - seed data
--  Demo logins:  admin@iqora.local / admin123
--                ravi@iqora.local  / teacher123
--                any student below    / student123
-- ============================================================================
-- (Database selection is handled by the connection string / environment)
-- ------------------------------------------------------------- USERS ------
SET @pw := '$2y$10$qglipCaLOQj/deIpDDO6Uu5IaU7Xrz0GBdi9BBI4PFzh40eB.gt9.';  -- student123

INSERT INTO users (id, name, email, password_hash, role, roll_no, year_level, department, avatar_seed) VALUES
(1,'System Administrator','admin@iqora.local','$2y$10$fiQ6AxU9r9EA.C0NjxTrTuYABR0eYVqr3VHGgobA1q85OyZ9lLJ2a','admin',NULL,NULL,'Information Technology','AD'),
(2,'N. R. Ravi','ravi@iqora.local','$2y$10$NrchE.Qx25/aXV0vmaJn5erWFw6yw6rjQ/4Ex/n1rQP426zgG/gEC','teacher',NULL,NULL,'Information Technology','RV'),

-- ---- Third year (DIT-III) ----
(3,'Vashan Karthik','vashan@iqora.local',@pw,'student','23IT01',3,'DIT-III','VK'),
(4,'Rohinth','rohinth@iqora.local',@pw,'student','23IT02',3,'DIT-III','RO'),
(5,'Pranish','pranish@iqora.local',@pw,'student','23IT03',3,'DIT-III','PR'),
(6,'Mohammed Sarjun','sarjun@iqora.local',@pw,'student','23IT04',3,'DIT-III','MS'),
(7,'Mohammed Danish','danish@iqora.local',@pw,'student','23IT05',3,'DIT-III','MD'),

-- ---- Second year (DIT-II) ----
(8,'Aravind Kumar','aravind@iqora.local',@pw,'student','24IT01',2,'DIT-II','AK'),
(9,'Divya Shree','divya@iqora.local',@pw,'student','24IT02',2,'DIT-II','DS'),
(10,'Karthikeyan M','karthikeyan@iqora.local',@pw,'student','24IT03',2,'DIT-II','KM'),
(11,'Nivetha R','nivetha@iqora.local',@pw,'student','24IT04',2,'DIT-II','NR'),
(12,'Suriya Prakash','suriya@iqora.local',@pw,'student','24IT05',2,'DIT-II','SP'),

-- ---- First year (DIT-I) ----
(13,'Abinaya S','abinaya@iqora.local',@pw,'student','25IT01',1,'DIT-I','AS'),
(14,'Hari Prasad','hari@iqora.local',@pw,'student','25IT02',1,'DIT-I','HP'),
(15,'Keerthana V','keerthana@iqora.local',@pw,'student','25IT03',1,'DIT-I','KV'),
(16,'Naveen Raj','naveen@iqora.local',@pw,'student','25IT04',1,'DIT-I','NJ'),
(17,'Sandhiya P','sandhiya@iqora.local',@pw,'student','25IT05',1,'DIT-I','SD');

INSERT INTO user_points (user_id, points, level, streak_days, last_activity)
SELECT id, 0, 1, 0, NULL FROM users WHERE role='student';

-- ---------------------------------------------------------- SUBJECTS ------
-- semester 1..6; year_level is CEIL(semester / 2)
INSERT INTO subjects (id, code, name, description, semester, year_level, department, created_by) VALUES
-- Year 1
(4,'IT101','Fundamentals of Computing','How a computer is organised, how it represents data, and what an operating system does.',1,1,'Information Technology',2),
(5,'IT102','Programming Fundamentals','Problem solving with algorithms, flowcharts, variables, decisions and loops.',2,1,'Information Technology',2),
-- Year 2
(6,'IT201','Object-Oriented Programming','Classes, objects, inheritance, polymorphism and exception handling.',3,2,'Information Technology',2),
(7,'IT202','Computer Networks','Network models, addressing, routing and the basics of network security.',4,2,'Information Technology',2),
-- Year 3
(1,'IT301','Database Management Systems','Relational modelling, normalization, SQL and transaction control.',5,3,'Information Technology',2),
(2,'IT302','Programming in C','Procedural programming fundamentals: types, control flow, functions, arrays and pointers.',5,3,'Information Technology',2),
(3,'IT303','Data Structures','Linear and non-linear structures, sorting, searching and graph algorithms.',6,3,'Information Technology',2);

-- ------------------------------------------------------------ TOPICS -----
INSERT INTO topics (id, subject_id, name, description, sequence, difficulty) VALUES
(1,1,'ER Model & Relational Design','Entities, attributes, relationships and mapping ER diagrams to tables.',1,'easy'),
(2,1,'Normalization','Functional dependencies and 1NF through BCNF.',2,'hard'),
(3,1,'SQL Queries','DDL, DML, joins, grouping and sub-queries.',3,'medium'),
(4,1,'Transactions & Concurrency','ACID properties, schedules, locking and deadlock.',4,'hard'),
(5,1,'Indexing & Storage','B+ trees, hashing and query performance.',5,'medium'),

(6,2,'Variables & Data Types','Storage classes, type sizes, constants and operators.',1,'easy'),
(7,2,'Control Structures','if/else, switch, and the three loop forms.',2,'easy'),
(8,2,'Functions & Recursion','Declaration, call by value, scope and recursive design.',3,'medium'),
(9,2,'Arrays & Strings','1-D/2-D arrays and the standard string library.',4,'medium'),
(10,2,'Pointers & Memory','Address arithmetic, dynamic allocation and pointer pitfalls.',5,'hard'),

(11,3,'Arrays & Linked Lists','Contiguous vs linked storage and their trade-offs.',1,'easy'),
(12,3,'Stacks & Queues','LIFO/FIFO structures and their applications.',2,'easy'),
(13,3,'Trees & BST','Binary trees, traversals and search-tree operations.',3,'medium'),
(14,3,'Sorting Algorithms','Comparison sorts and their complexity behaviour.',4,'medium'),
(15,3,'Graphs & Traversal','Representations, BFS/DFS and shortest paths.',5,'hard');

-- First year: IT101 Fundamentals of Computing
INSERT INTO topics (id, subject_id, name, description, sequence, difficulty) VALUES
(16,4,'Computer Organisation','CPU, memory, input/output and how they fit together.',1,'easy'),
(17,4,'Number Systems','Binary, octal, hexadecimal and conversion between them.',2,'medium'),
(18,4,'Operating System Basics','What an OS does: processes, memory and files.',3,'medium'),
(19,4,'Files & Storage','Storage devices, file organisation and backups.',4,'easy'),

-- First year: IT102 Programming Fundamentals
(20,5,'Algorithms & Flowcharts','Writing a clear sequence of steps before writing code.',1,'easy'),
(21,5,'Variables & Operators','Storing values and combining them with operators.',2,'easy'),
(22,5,'Decision Making','if, else and the conditions that drive them.',3,'medium'),
(23,5,'Loops & Iteration','Repeating work with for and while loops.',4,'medium'),

-- Second year: IT201 Object-Oriented Programming
(24,6,'Classes & Objects','Defining a class and creating objects from it.',1,'easy'),
(25,6,'Inheritance','Reusing and extending a base class.',2,'medium'),
(26,6,'Polymorphism','Overloading, overriding and dynamic dispatch.',3,'hard'),
(27,6,'Exception Handling','try, catch, finally and when to use them.',4,'medium'),

-- Second year: IT202 Computer Networks
(28,7,'Network Models','The OSI and TCP/IP layered models.',1,'medium'),
(29,7,'IP Addressing','IPv4 classes, subnet masks and private ranges.',2,'hard'),
(30,7,'Routing Basics','How packets find their way across networks.',3,'medium'),
(31,7,'Network Security','Firewalls, encryption and common attacks.',4,'medium');

-- ------------------------------------------------------- ENROLLMENTS -----
-- A student is enrolled only in the subjects taught in their own year.
INSERT INTO enrollments (user_id, subject_id, role_in)
SELECT u.id, s.id, 'student'
  FROM users u JOIN subjects s ON s.year_level = u.year_level
 WHERE u.role = 'student';

-- The one teacher currently covers every year.
INSERT INTO enrollments (user_id, subject_id, role_in)
SELECT 2, s.id, 'teacher' FROM subjects s;

-- ------------------------------------------------------------ BADGES -----
INSERT INTO badges (id, code, name, description, icon) VALUES
(1,'first_steps','First Steps','Complete your very first quiz.','play'),
(2,'quiz_master','Quiz Master','Complete 10 quizzes.','quiz'),
(3,'perfect_score','Perfect Score','Score 100% on any quiz.','target'),
(4,'topic_mastery','Topic Master','Reach strong mastery in any topic.','award'),
(5,'streak_3','On a Roll','Practise 3 days in a row.','flame'),
(6,'streak_7','Unstoppable','Practise 7 days in a row.','flame'),
(7,'comeback','Comeback','Turn a weak topic into a strong one.','progress'),
(8,'path_finisher','Path Finisher','Finish every step in a learning path.','path'),
(9,'speed_demon','Quick Thinker','Finish a quiz in half the time with 80% or more correct.','zap'),
(10,'explorer','Explorer','Take a quiz in all three subjects.','layers');

-- ----------------------------------------------------------- QUIZZES -----
INSERT INTO quizzes (id, subject_id, topic_id, title, description, difficulty, time_limit_sec, is_diagnostic, created_by) VALUES
(1,1,1,'ER Model & Relational Design - Diagnostic','Topic-wise diagnostic on entities, relationships and ER-to-table mapping.','easy',300,1,2),
(2,1,2,'Normalization - Diagnostic','Functional dependencies and normal forms up to BCNF.','hard',360,1,2),
(3,1,3,'SQL Queries - Diagnostic','Joins, grouping, sub-queries and DML basics.','medium',330,1,2),
(4,1,4,'Transactions & Concurrency - Diagnostic','ACID, schedules, locking and deadlock handling.','hard',360,1,2),
(5,1,5,'Indexing & Storage - Diagnostic','B+ trees, hashing and access-path selection.','medium',330,1,2),
(6,2,6,'Variables & Data Types - Diagnostic','Types, sizes, storage classes and operators.','easy',300,1,2),
(7,2,7,'Control Structures - Diagnostic','Branching and looping constructs in C.','easy',300,1,2),
(8,2,8,'Functions & Recursion - Diagnostic','Parameter passing, scope and recursion.','medium',330,1,2),
(9,2,9,'Arrays & Strings - Diagnostic','Array indexing and the C string library.','medium',330,1,2),
(10,2,10,'Pointers & Memory - Diagnostic','Pointer arithmetic and dynamic allocation.','hard',360,1,2),
(11,3,11,'Arrays & Linked Lists - Diagnostic','Contiguous versus linked storage trade-offs.','easy',300,1,2),
(12,3,12,'Stacks & Queues - Diagnostic','LIFO and FIFO behaviour and applications.','easy',300,1,2),
(13,3,13,'Trees & BST - Diagnostic','Binary tree traversals and BST operations.','medium',330,1,2),
(14,3,14,'Sorting Algorithms - Diagnostic','Complexity and behaviour of common sorts.','medium',330,1,2),
(15,3,15,'Graphs & Traversal - Diagnostic','Graph representations, BFS/DFS and shortest paths.','hard',360,1,2);

-- --------------------------------------------------------- QUESTIONS -----
INSERT INTO questions (quiz_id, topic_id, question_text, option_a, option_b, option_c, option_d, correct_option, explanation, difficulty, expected_sec) VALUES
-- Topic 1: ER Model
(1,1,'In an ER diagram, an attribute that can be divided into smaller sub-parts is called:','Derived attribute','Composite attribute','Multivalued attribute','Key attribute','B','A composite attribute such as Address splits into Street, City and PIN.','easy',40),
(1,1,'A relationship in which an entity of one set relates to at most one entity of another set, and vice versa, is:','One-to-one','One-to-many','Many-to-many','Total participation','A','Each side maps to at most one instance, which is the definition of 1:1.','easy',35),
(1,1,'When mapping a many-to-many relationship to tables, you must create:','A single merged table','A separate junction table holding both keys','A view over both entity tables','No extra structure at all','B','M:N cannot be stored in either entity table, so a junction table carries both foreign keys.','medium',45),
(1,1,'An entity type that has no key attribute of its own is called:','Strong entity','Weak entity','Recursive entity','Associative entity','B','A weak entity depends on an owner entity and uses a partial key plus the owner key.','medium',45),
(1,1,'Total participation of entity E in relationship R means:','Some entities of E take part in R','Every entity of E must take part in R','No entity of E takes part in R','E is the primary key of R','B','Total participation, drawn with a double line, requires every instance to participate.','medium',45),
-- Topic 2: Normalization
(2,2,'A relation is in 1NF when:','It has no partial dependency','All attribute values are atomic','It has no transitive dependency','Every determinant is a candidate key','B','First normal form only demands atomic, single-valued attributes.','easy',40),
(2,2,'Removing partial dependency on a composite primary key takes a relation to:','1NF','2NF','3NF','BCNF','B','2NF requires every non-key attribute to depend on the whole key, not part of it.','medium',45),
(2,2,'A transitive dependency is eliminated in:','1NF','2NF','3NF','4NF','C','3NF removes non-key attributes that depend on other non-key attributes.','medium',45),
(2,2,'A relation is in BCNF if, for every functional dependency X to Y:','X is a superkey','Y is a superkey','X is a foreign key','Y is atomic','A','BCNF strengthens 3NF by requiring every determinant to be a superkey.','hard',55),
(2,2,'Given R(A,B,C) with A to B and B to C, which normal form does R violate?','1NF','2NF','3NF','It violates none','C','C depends transitively on A through B, which 3NF disallows.','hard',60),
-- Topic 3: SQL
(3,3,'Which SQL clause filters rows after grouping has been applied?','WHERE','HAVING','GROUP BY','ORDER BY','B','WHERE filters rows before grouping, HAVING filters the resulting groups.','easy',40),
(3,3,'Which join returns every row from the left table plus matches from the right?','INNER JOIN','LEFT OUTER JOIN','RIGHT OUTER JOIN','CROSS JOIN','B','LEFT OUTER JOIN preserves all left rows, padding with NULL where no match exists.','easy',40),
(3,3,'What does SELECT COUNT(*) FROM student count?','Only rows with no NULL values','All rows in the table','Only distinct rows','Only indexed rows','B','COUNT(*) counts every row regardless of NULLs; COUNT(col) skips NULLs.','medium',45),
(3,3,'Which statement removes all rows but keeps the table structure and cannot be rolled back easily?','DELETE','DROP','TRUNCATE','ALTER','C','TRUNCATE is a DDL operation that deallocates pages without logging each row.','medium',45),
(3,3,'A sub-query that references a column from the outer query is called:','Nested sub-query','Correlated sub-query','Scalar sub-query','Derived table','B','A correlated sub-query is re-evaluated once per outer row.','hard',55),
-- Topic 4: Transactions
(4,4,'The ACID property guaranteeing that a transaction either fully completes or has no effect is:','Atomicity','Consistency','Isolation','Durability','A','Atomicity makes the transaction an all-or-nothing unit of work.','easy',40),
(4,4,'Durability in a DBMS is normally implemented using:','Row-level locks','Write-ahead logging and recovery','Two-phase commit only','Cursor stability','B','WAL forces log records to stable storage so committed work survives a crash.','medium',50),
(4,4,'Two-phase locking guarantees:','Deadlock freedom','Conflict serializability','No cascading rollback','Zero blocking','B','2PL produces conflict-serializable schedules but does not prevent deadlock.','hard',55),
(4,4,'A dirty read happens when a transaction reads data that:','Has been committed','Was written by an uncommitted transaction','Is stored in an index','Is locked in shared mode','B','Reading uncommitted data risks reading a value that is later rolled back.','medium',45),
(4,4,'Deadlock between two transactions is commonly resolved by:','Waiting indefinitely','Aborting one of them as a victim','Upgrading both to exclusive locks','Disabling logging','B','The deadlock detector picks a victim transaction and rolls it back.','medium',50),
-- Topic 5: Indexing
(5,5,'In a B+ tree index, actual data pointers are stored:','In every node','Only in leaf nodes','Only in the root','In a separate hash table','B','B+ trees keep keys in internal nodes and all record pointers in linked leaves.','medium',45),
(5,5,'A clustered index determines:','The logical order of columns','The physical order of rows in storage','The number of indexes allowed','The isolation level','B','Because rows are physically ordered, a table can have only one clustered index.','medium',45),
(5,5,'Hash indexing performs poorly for:','Equality lookups','Range queries','Primary key access','Exact-match joins','B','A hash scatters neighbouring keys, so ranges require a full scan.','medium',45),
(5,5,'Adding many indexes to a heavily-written table mainly hurts:','SELECT latency','INSERT and UPDATE cost','Disk read bandwidth','Connection limits','B','Every write must also maintain each index structure.','easy',40),
(5,5,'A dense index has an entry for:','Every search-key value in the file','Only the first key of each block','Only non-null keys','Only clustered keys','A','A sparse index stores one entry per block instead of per record.','hard',55),
-- Topic 6: Variables & Data Types
(6,6,'Which storage class keeps a local variable alive across function calls?','auto','register','static','extern','C','A static local retains its value between invocations of the function.','easy',35),
(6,6,'The size of an int on a typical 32-bit compiler is:','1 byte','2 bytes','4 bytes','8 bytes','C','Most modern 32-bit and 64-bit compilers use a 4-byte int.','easy',35),
(6,6,'What does the const qualifier do?','Allocates the variable in ROM','Prevents the value from being modified after initialisation','Makes the variable global','Forces register storage','B','const tells the compiler to reject assignments to that object.','easy',35),
(6,6,'Which operator returns the remainder of an integer division?','/','%','//','div','B','The modulus operator % yields the remainder.','easy',30),
(6,6,'In C, the expression 7/2 evaluates to:','3.5','3','4','Undefined','B','Both operands are ints, so integer division truncates towards zero.','medium',40),
-- Topic 7: Control Structures
(7,7,'Which loop is guaranteed to execute its body at least once?','for','while','do-while','Nested for','C','do-while tests the condition after running the body.','easy',35),
(7,7,'The break statement inside a switch is used to:','Exit the program','Skip to the next case','Exit the switch block','Restart the switch','C','Without break, execution falls through into subsequent cases.','easy',35),
(7,7,'The continue statement inside a loop:','Ends the loop entirely','Skips the rest of the current iteration','Restarts the program','Returns from the function','B','continue jumps to the next iteration test.','easy',35),
(7,7,'How many times does for(i=0;i<5;i++) execute its body?','4','5','6','Infinite','B','i takes values 0,1,2,3,4, which is five iterations.','easy',35),
(7,7,'Which construct is best for selecting among many constant integer values?','Nested if-else','switch','while','goto','B','switch compares one expression against constant case labels.','medium',40),
-- Topic 8: Functions & Recursion
(8,8,'In C, arguments are passed to functions by default using:','Call by reference','Call by value','Call by name','Call by pointer','B','C copies argument values; references are simulated with pointers.','easy',40),
(8,8,'Every recursive function must have:','A loop','A base case that stops recursion','A global variable','A return type of void','B','Without a terminating base case the recursion never stops.','easy',40),
(8,8,'What does a recursive factorial function return for n = 0?','0','1','Undefined','Infinite loop','B','0! is defined as 1, which serves as the base case.','medium',45),
(8,8,'A function declared static in a C file is:','Visible to all files','Visible only within that file','Stored in the heap','Automatically inline','B','static at file scope gives the function internal linkage.','medium',50),
(8,8,'Recursion generally uses more memory than iteration because:','It allocates on the heap','Each call adds a stack frame','It duplicates global data','It disables optimisation','B','Every pending call keeps its own activation record on the stack.','medium',50),
-- Topic 9: Arrays & Strings
(9,9,'The index of the first element of a C array is:','1','0','-1','Depends on the compiler','B','C arrays are zero-indexed.','easy',30),
(9,9,'Every C string is terminated by:','A newline','A null character \\0','A space','The EOF marker','B','The null terminator marks the end of the character sequence.','easy',35),
(9,9,'For char s[] = "IQORA", what does strlen(s) return?','6','7','8','9','B','strlen counts characters up to but not including the null terminator.','medium',45),
(9,9,'Which function copies one string into another?','strcat','strcpy','strcmp','strchr','B','strcpy copies the source string including its terminator.','easy',35),
(9,9,'How much memory does int a[3][4] occupy with a 4-byte int?','12 bytes','16 bytes','48 bytes','24 bytes','C','3 x 4 x 4 bytes equals 48 bytes.','medium',50),
-- Topic 10: Pointers
(10,10,'Which operator returns the address of a variable?','*','&','->','.','B','The address-of operator & yields a pointer to its operand.','easy',35),
(10,10,'If int *p points to an int at address 1000, what is p+1 with a 4-byte int?','1001','1002','1004','1008','C','Pointer arithmetic scales by the size of the pointed-to type.','medium',50),
(10,10,'Which function allocates memory and initialises it to zero?','malloc','calloc','realloc','free','B','calloc zero-fills the block it allocates.','medium',45),
(10,10,'Dereferencing a pointer that was never initialised causes:','A compile error','Undefined behaviour at runtime','An automatic null check','A memory leak','B','Reading through a wild pointer is undefined behaviour.','hard',55),
(10,10,'A memory leak occurs when:','free is called twice','Allocated memory is never freed','A pointer is set to NULL','Memory is allocated on the stack','B','Heap memory that loses its last reference can never be reclaimed.','medium',50),
-- Topic 11: Arrays & Linked Lists
(11,11,'Accessing the i-th element of an array takes:','O(1)','O(log n)','O(n)','O(n log n)','A','Address arithmetic locates any index in constant time.','easy',35),
(11,11,'Inserting at the head of a singly linked list takes:','O(1)','O(log n)','O(n)','O(n^2)','A','Only the head pointer and one next pointer change.','easy',40),
(11,11,'The main advantage of a linked list over an array is:','Faster random access','Better cache locality','Dynamic size without shifting elements','Lower memory per element','C','Linked nodes grow and shrink without reallocating or shifting.','medium',45),
(11,11,'In a doubly linked list, each node stores:','One pointer','Two pointers','Three pointers','No pointers','B','Each node keeps a previous and a next reference.','easy',35),
(11,11,'Searching for a value in an unsorted singly linked list takes:','O(1)','O(log n)','O(n)','O(n log n)','C','You must walk the chain node by node.','medium',45),
-- Topic 12: Stacks & Queues
(12,12,'A stack follows which ordering discipline?','FIFO','LIFO','Priority','Random','B','The last element pushed is the first popped.','easy',30),
(12,12,'Which data structure is used to evaluate postfix expressions?','Queue','Stack','Linked list','Graph','B','Operands are pushed and popped as operators are encountered.','easy',40),
(12,12,'Removing an element from a queue is called:','Push','Pop','Dequeue','Peek','C','Dequeue removes from the front of the queue.','easy',30),
(12,12,'A circular queue is preferred over a linear queue because it:','Sorts elements automatically','Reuses freed space at the front','Allows random access','Removes the need for a rear pointer','B','Wrapping the rear index reclaims slots vacated by dequeues.','medium',50),
(12,12,'Which structure best models recursive function calls?','Queue','Stack','Heap','Hash table','B','Activation records are pushed and popped in LIFO order.','medium',45),
-- Topic 13: Trees & BST
(13,13,'An in-order traversal of a binary search tree visits keys in:','Random order','Ascending sorted order','Descending sorted order','Level order','B','In-order on a BST yields the sorted sequence.','easy',40),
(13,13,'The maximum number of nodes at level L of a binary tree (root at level 0) is:','L','2L','2^L','L^2','C','Each level can double the node count.','medium',45),
(13,13,'Searching in a balanced BST with n nodes takes:','O(1)','O(log n)','O(n)','O(n log n)','B','Each comparison discards half the remaining subtree.','medium',45),
(13,13,'A binary tree in which every node has either 0 or 2 children is called:','Complete','Full','Perfect','Skewed','B','A full (strictly binary) tree forbids single-child nodes.','medium',50),
(13,13,'Inserting sorted data into an unbalanced BST degrades search to:','O(1)','O(log n)','O(n)','O(n^2)','C','The tree degenerates into a linked list.','hard',55),
-- Topic 14: Sorting
(14,14,'The average time complexity of quicksort is:','O(n)','O(n log n)','O(n^2)','O(log n)','B','Balanced partitions give n log n on average.','easy',40),
(14,14,'Which sorting algorithm has O(n^2) worst case but O(n) best case on nearly sorted data?','Merge sort','Bubble sort with early exit','Heap sort','Quick sort','B','An optimised bubble sort stops after a pass with no swaps.','medium',50),
(14,14,'Merge sort requires extra space of:','O(1)','O(log n)','O(n)','O(n^2)','C','Merging needs an auxiliary array the size of the input.','medium',45),
(14,14,'A sorting algorithm is stable if it:','Runs in O(n log n) always','Preserves the relative order of equal keys','Uses no extra memory','Works only on integers','B','Stability matters when sorting on successive keys.','medium',50),
(14,14,'The worst case of quicksort O(n^2) occurs when the pivot is:','Always the median','Always the smallest or largest element','Chosen randomly','The middle element','B','Maximally unbalanced partitions produce n levels of recursion.','hard',55),
-- Topic 15: Graphs
(15,15,'Breadth-first search uses which auxiliary structure?','Stack','Queue','Priority queue','Hash map','B','BFS explores level by level using a FIFO queue.','easy',40),
(15,15,'An adjacency matrix for a graph with V vertices needs space:','O(V)','O(E)','O(V^2)','O(V+E)','C','The matrix stores a cell for every ordered vertex pair.','medium',45),
(15,15,'Which algorithm finds shortest paths from one source with non-negative weights?','Kruskal','Dijkstra','Floyd-Warshall','Prim','B','Dijkstra greedily settles the nearest unvisited vertex.','medium',50),
(15,15,'Depth-first search is naturally implemented with:','A queue','A stack or recursion','A heap','A hash table','B','DFS backtracks in LIFO order.','easy',40),
(15,15,'A topological ordering exists only for graphs that are:','Undirected','Directed and acyclic','Complete','Weighted','B','A cycle makes a consistent linear ordering impossible.','hard',55);

-- --------------------------------------------------- RESOURCE LIBRARY ----
INSERT INTO resources (topic_id, title, type, url, description, difficulty, est_minutes, added_by) VALUES
(1,'ER Diagrams from Scratch','note',NULL,'Walkthrough of entities, attributes, cardinality and how each maps to a table.','easy',12,2),
(1,'ER to Relational Mapping - Worked Example','video','https://www.youtube.com/results?search_query=ER+to+relational+mapping','Converts a full ER diagram into normalised tables step by step.','medium',18,2),
(1,'Weak Entities and Participation Constraints','pdf','https://www.db-book.com/','Reference chapter covering weak entities and total participation.','medium',20,2),
(2,'Normalization 1NF to BCNF - Cheat Sheet','note',NULL,'Compact rules with a counter-example for each normal form violation.','easy',10,2),
(2,'Functional Dependency Drills','practice',NULL,'Twenty short exercises on deriving closures and candidate keys.','hard',30,2),
(2,'Why BCNF is Stricter Than 3NF','video','https://www.youtube.com/results?search_query=BCNF+vs+3NF','Explains the determinant-must-be-superkey rule with examples.','hard',15,2),
(3,'SQL Joins Visual Guide','note',NULL,'Every join type illustrated with a small paired dataset.','easy',12,2),
(3,'GROUP BY and HAVING in Practice','video','https://www.youtube.com/results?search_query=sql+group+by+having','Shows exactly when a filter belongs in WHERE versus HAVING.','medium',14,2),
(3,'Sub-query and Correlated Query Workbook','practice',NULL,'Progressive query-writing tasks against a sample schema.','medium',35,2),
(4,'ACID Properties Explained','note',NULL,'Each property defined with a failure scenario that motivates it.','easy',10,2),
(4,'Two-Phase Locking and Serializability','pdf','https://www.db-book.com/','Formal treatment of 2PL, schedules and conflict serializability.','hard',25,2),
(4,'Deadlock Detection and Recovery','video','https://www.youtube.com/results?search_query=dbms+deadlock+detection','Wait-for graphs and victim selection walked through visually.','hard',16,2),
(5,'B+ Tree Index Internals','note',NULL,'Node structure, fan-out and why leaves are linked.','medium',15,2),
(5,'Clustered vs Non-Clustered Indexes','video','https://www.youtube.com/results?search_query=clustered+vs+nonclustered+index','Physical ordering explained with storage diagrams.','medium',12,2),
(5,'When Indexes Hurt Performance','note',NULL,'Write amplification and index maintenance cost on busy tables.','hard',14,2),
(6,'C Data Types and Storage Classes','note',NULL,'auto, static, register and extern compared in one table.','easy',10,2),
(6,'Integer Division and Type Promotion','note',NULL,'Explains the 7/2 = 3 result and implicit conversion rules.','medium',12,2),
(6,'C Basics Crash Course','video','https://www.youtube.com/results?search_query=c+programming+data+types','Types, constants and operators for absolute beginners.','easy',20,2),
(7,'Loops and Branching in C','note',NULL,'for, while, do-while and switch with runnable snippets.','easy',12,2),
(7,'break vs continue - Common Mistakes','practice',NULL,'Trace-the-output exercises that expose fall-through bugs.','easy',20,2),
(7,'Choosing switch over if-else Chains','note',NULL,'When a jump table beats sequential comparisons.','medium',10,2),
(8,'Functions, Scope and Linkage','note',NULL,'Declaration versus definition, and what static means at file scope.','medium',14,2),
(8,'Recursion Explained with the Call Stack','video','https://www.youtube.com/results?search_query=recursion+call+stack+c','Animates stack frames for factorial and Fibonacci.','medium',18,2),
(8,'Recursion Practice Set','practice',NULL,'Ten problems from factorial up to Tower of Hanoi.','hard',40,2),
(9,'Arrays and the C String Library','note',NULL,'strlen, strcpy, strcat and strcmp with null-terminator pitfalls.','easy',12,2),
(9,'2-D Arrays and Memory Layout','note',NULL,'Row-major storage and how to compute total size.','medium',14,2),
(9,'String Manipulation Exercises','practice',NULL,'Reverse, palindrome and word-count drills.','medium',30,2),
(10,'Pointers - A Gentle Introduction','note',NULL,'Address-of, dereference and pointer declaration syntax.','medium',16,2),
(10,'Pointer Arithmetic and Type Scaling','video','https://www.youtube.com/results?search_query=c+pointer+arithmetic','Shows why p+1 advances by sizeof(type).','hard',15,2),
(10,'malloc, calloc, realloc and free','note',NULL,'Dynamic allocation with leak and double-free examples.','hard',18,2),
(11,'Arrays vs Linked Lists - Trade-offs','note',NULL,'Access, insertion and memory compared side by side.','easy',10,2),
(11,'Singly and Doubly Linked Lists','video','https://www.youtube.com/results?search_query=linked+list+data+structure','Node structure and pointer updates animated.','easy',16,2),
(11,'Linked List Operations Workbook','practice',NULL,'Insert, delete, reverse and detect-cycle implementations.','medium',35,2),
(12,'Stacks and Queues Fundamentals','note',NULL,'Core operations, overflow/underflow and typical uses.','easy',10,2),
(12,'Postfix Evaluation Using a Stack','video','https://www.youtube.com/results?search_query=postfix+evaluation+stack','Worked evaluation of an expression token by token.','medium',14,2),
(12,'Circular Queue Implementation','note',NULL,'Wrap-around indexing and the full-versus-empty problem.','medium',15,2),
(13,'Binary Trees and Traversals','note',NULL,'Pre-order, in-order, post-order and level-order compared.','medium',14,2),
(13,'BST Insert, Search and Delete','video','https://www.youtube.com/results?search_query=binary+search+tree+operations','All three delete cases handled visually.','medium',20,2),
(13,'Why Unbalanced BSTs Degrade','note',NULL,'Sorted-input skew and the motivation for AVL trees.','hard',12,2),
(14,'Sorting Algorithms Compared','note',NULL,'Time, space and stability for the six standard sorts.','easy',12,2),
(14,'Quicksort Partitioning Deep Dive','video','https://www.youtube.com/results?search_query=quicksort+partition','Pivot choice and the worst-case scenario explained.','hard',18,2),
(14,'Merge Sort and Auxiliary Space','note',NULL,'Divide-and-conquer with the O(n) space requirement.','medium',14,2),
(15,'Graph Representations','note',NULL,'Adjacency matrix versus adjacency list with space analysis.','medium',12,2),
(15,'BFS and DFS Side by Side','video','https://www.youtube.com/results?search_query=bfs+dfs+graph+traversal','Queue-based and stack-based traversal on the same graph.','medium',18,2),
(15,'Dijkstra and Topological Sort','pdf','https://algs4.cs.princeton.edu/home/','Shortest paths and DAG ordering with pseudocode.','hard',30,2);

-- ============================================================================
--  Year 1 and Year 2 quizzes, questions and resources
-- ============================================================================
INSERT INTO quizzes (id, subject_id, topic_id, title, description, difficulty, time_limit_sec, is_diagnostic, created_by) VALUES
(16,4,16,'Computer Organisation - Diagnostic','CPU, memory and input/output.','easy',240,1,2),
(17,4,17,'Number Systems - Diagnostic','Binary, octal and hexadecimal conversion.','medium',270,1,2),
(18,4,18,'Operating System Basics - Diagnostic','Processes, memory and files.','medium',270,1,2),
(19,4,19,'Files & Storage - Diagnostic','Storage devices and file organisation.','easy',240,1,2),
(20,5,20,'Algorithms & Flowcharts - Diagnostic','Steps, symbols and tracing.','easy',240,1,2),
(21,5,21,'Variables & Operators - Diagnostic','Types, assignment and operators.','easy',240,1,2),
(22,5,22,'Decision Making - Diagnostic','Conditions, if and else.','medium',270,1,2),
(23,5,23,'Loops & Iteration - Diagnostic','for and while loops.','medium',270,1,2),
(24,6,24,'Classes & Objects - Diagnostic','Defining classes and creating objects.','easy',240,1,2),
(25,6,25,'Inheritance - Diagnostic','Base and derived classes.','medium',270,1,2),
(26,6,26,'Polymorphism - Diagnostic','Overloading and overriding.','hard',300,1,2),
(27,6,27,'Exception Handling - Diagnostic','try, catch and finally.','medium',270,1,2),
(28,7,28,'Network Models - Diagnostic','OSI and TCP/IP layers.','medium',270,1,2),
(29,7,29,'IP Addressing - Diagnostic','Classes, masks and private ranges.','hard',300,1,2),
(30,7,30,'Routing Basics - Diagnostic','How packets are forwarded.','medium',270,1,2),
(31,7,31,'Network Security - Diagnostic','Firewalls, encryption and attacks.','medium',270,1,2);

INSERT INTO questions (quiz_id, topic_id, question_text, option_a, option_b, option_c, option_d, correct_option, explanation, difficulty, expected_sec) VALUES
-- 16 Computer Organisation
(16,16,'Which part of the CPU performs arithmetic and logical operations?','Control Unit','Arithmetic Logic Unit','Register file','Cache','B','The ALU carries out the actual calculations and comparisons.','easy',40),
(16,16,'Which memory loses its contents when power is switched off?','ROM','RAM','Hard disk','Flash drive','B','RAM is volatile, so its contents disappear without power.','easy',35),
(16,16,'Which of these is an input device?','Monitor','Printer','Keyboard','Speaker','C','A keyboard sends data into the computer.','easy',30),
(16,16,'The speed of a CPU is commonly measured in:','Bytes','Hertz','Pixels','Volts','B','Clock speed is measured in hertz, usually gigahertz.','easy',35),
-- 17 Number Systems
(17,17,'The binary number 1010 equals which decimal value?','8','10','12','14','B','8 + 0 + 2 + 0 = 10.','easy',45),
(17,17,'How many digits does the hexadecimal system use?','8','10','16','2','C','Hexadecimal uses 0-9 plus A-F, which is 16 symbols.','easy',35),
(17,17,'The decimal number 255 in binary is:','11111111','10101010','11110000','10000000','A','255 is the largest value eight bits can hold.','medium',55),
(17,17,'Which base does the octal system use?','2','8','10','16','B','Octal is base 8, using digits 0 to 7.','easy',30),
-- 18 Operating System Basics
(18,18,'A program in execution is called a:','File','Process','Driver','Folder','B','A process is a running instance of a program.','easy',40),
(18,18,'Which of these is NOT a function of an operating system?','Memory management','Process scheduling','Compiling source code','File management','C','Compiling is done by a compiler, not the OS.','medium',50),
(18,18,'Deadlock occurs when processes:','Run too quickly','Each wait for a resource the other holds','Use too little memory','Finish at the same time','B','Circular waiting on held resources produces deadlock.','medium',55),
(18,18,'Virtual memory allows a computer to:','Increase CPU speed','Use disk space as if it were RAM','Delete unused files','Compress the hard disk','B','Pages are swapped between RAM and disk to extend usable memory.','medium',50),
-- 19 Files & Storage
(19,19,'Which storage device has no moving parts?','Hard disk drive','Solid state drive','CD-ROM drive','Floppy disk','B','An SSD stores data in flash memory with no moving parts.','easy',35),
(19,19,'A file extension usually indicates the:','File size','File type','File owner','File date','B','The extension tells the OS which program handles the file.','easy',30),
(19,19,'Which unit is largest?','Kilobyte','Megabyte','Gigabyte','Terabyte','D','Each step multiplies by roughly 1024.','easy',30),
(19,19,'The main reason for taking backups is to:','Free up disk space','Recover data after loss or failure','Speed up the computer','Organise files','B','Backups exist so data survives hardware failure or mistakes.','easy',35),
-- 20 Algorithms & Flowcharts
(20,20,'An algorithm must always:','Be written in C','Terminate after a finite number of steps','Use a loop','Contain a flowchart','B','Finiteness is a defining property of an algorithm.','easy',40),
(20,20,'In a flowchart, a diamond shape represents:','A process','A decision','Input or output','The start','B','The diamond is the decision symbol with two or more exits.','easy',35),
(20,20,'Which symbol marks the start or end of a flowchart?','Rectangle','Diamond','Oval','Parallelogram','C','The oval, or terminator, marks the beginning and end.','easy',30),
(20,20,'Writing steps in plain language before coding is called:','Compiling','Pseudocode','Debugging','Linking','B','Pseudocode describes logic without language syntax.','easy',35),
-- 21 Variables & Operators
(21,21,'A variable is best described as:','A fixed value','A named place to store a value','A type of loop','An error message','B','The name refers to a storage location whose value can change.','easy',35),
(21,21,'Which operator checks whether two values are equal?','=','==','!=','<=','B','A single = assigns; == compares.','easy',35),
(21,21,'What is the result of 10 % 3?','3','1','0','30','B','The modulus operator returns the remainder, which is 1.','medium',45),
(21,21,'Which of these is a valid variable name in most languages?','2count','count_2','count 2','count-2','B','Names may not start with a digit or contain spaces or hyphens.','easy',40),
-- 22 Decision Making
(22,22,'An if statement executes its block when the condition is:','False','True','Zero','Null','B','The block runs only when the condition evaluates to true.','easy',35),
(22,22,'Which operator means logical AND in most languages?','&&','||','!','++','A','&& is true only when both sides are true.','easy',35),
(22,22,'Given x = 5, what does (x > 3 && x < 10) evaluate to?','true','false','5','error','A','Both comparisons are true, so the whole expression is true.','medium',45),
(22,22,'An else block runs when:','The if condition is true','The if condition is false','The loop ends','The program starts','B','else covers every case the if condition did not.','easy',35),
-- 23 Loops & Iteration
(23,23,'Which loop should you use when the number of repetitions is known in advance?','while','do-while','for','goto','C','A for loop states its start, end and step in one line.','easy',40),
(23,23,'A loop that never ends is called:','A nested loop','An infinite loop','A recursive loop','A broken loop','B','An infinite loop has a condition that never becomes false.','easy',35),
(23,23,'How many times does a loop from i = 1 to i <= 5 run?','4','5','6','Infinite','B','i takes the values 1 through 5.','easy',40),
(23,23,'A loop placed inside another loop is called:','A double loop','A nested loop','A parallel loop','A chained loop','B','The inner loop runs fully for each pass of the outer loop.','medium',45),
-- 24 Classes & Objects
(24,24,'A class is best described as:','An object in memory','A blueprint for creating objects','A type of loop','A database table','B','The class defines structure and behaviour; objects are instances.','easy',40),
(24,24,'Creating an object from a class is called:','Compiling','Instantiation','Inheritance','Overloading','B','Instantiation allocates an object from the class definition.','easy',40),
(24,24,'A special method that runs when an object is created is a:','Destructor','Constructor','Accessor','Mutator','B','The constructor initialises the new object.','easy',40),
(24,24,'Hiding internal data behind methods is called:','Inheritance','Encapsulation','Polymorphism','Abstraction','B','Encapsulation keeps state private and exposes controlled access.','medium',50),
-- 25 Inheritance
(25,25,'Inheritance allows a class to:','Run faster','Reuse members of another class','Store more data','Compile without errors','B','A derived class inherits the base class members.','easy',40),
(25,25,'The class that is inherited from is called the:','Child class','Base class','Inner class','Abstract class','B','It is also called the parent or superclass.','easy',35),
(25,25,'A class inheriting from more than one base class is:','Single inheritance','Multiple inheritance','Multilevel inheritance','Hybrid inheritance','B','Multiple inheritance has more than one direct parent.','medium',50),
(25,25,'Which access level allows a derived class to use a member but hides it from outside code?','public','private','protected','static','C','protected is visible to subclasses but not to unrelated code.','medium',50),
-- 26 Polymorphism
(26,26,'Two methods in the same class with the same name but different parameters is:','Overriding','Overloading','Inheritance','Encapsulation','B','Overloading distinguishes methods by their parameter list.','medium',50),
(26,26,'Redefining a base class method in a derived class is:','Overloading','Overriding','Shadowing','Casting','B','Overriding replaces the inherited behaviour.','medium',50),
(26,26,'Method overloading is resolved:','At run time','At compile time','By the operating system','By the user','B','The compiler picks the version from the argument types.','hard',55),
(26,26,'Which keyword commonly marks a method as overridable?','static','final','virtual','const','C','virtual tells the compiler to dispatch the call dynamically.','hard',55),
-- 27 Exception Handling
(27,27,'Code that might raise an error is placed inside which block?','catch','try','finally','throw','B','The try block is monitored for exceptions.','easy',40),
(27,27,'Which block always runs, whether or not an exception occurred?','try','catch','finally','throw','C','finally is used for cleanup such as closing files.','medium',45),
(27,27,'Dividing an integer by zero usually raises:','A syntax error','A runtime exception','A warning','Nothing at all','B','It is detected while the program runs, not while compiling.','medium',45),
(27,27,'Catching every exception with one general handler is discouraged because it:','Runs slowly','Hides the real cause of errors','Uses more memory','Breaks inheritance','B','A broad catch swallows problems you would rather see.','hard',55),
-- 28 Network Models
(28,28,'How many layers does the OSI model have?','4','5','7','9','C','The OSI model defines seven layers.','easy',40),
(28,28,'Which OSI layer is responsible for routing?','Data Link','Network','Transport','Session','B','The network layer handles logical addressing and routing.','medium',50),
(28,28,'Which protocol provides reliable, connection-oriented delivery?','UDP','TCP','IP','ICMP','B','TCP acknowledges and retransmits lost segments.','medium',45),
(28,28,'The physical layer is concerned with:','File formats','Bits on the medium','Routing tables','Encryption','B','It defines voltages, cables and signalling.','easy',40),
-- 29 IP Addressing
(29,29,'How many bits are in an IPv4 address?','16','32','64','128','B','IPv4 uses four octets, so 32 bits.','easy',40),
(29,29,'Which of these is a private IPv4 address?','8.8.8.8','192.168.1.10','172.15.0.1','200.1.1.1','B','192.168.0.0/16 is reserved for private networks.','medium',50),
(29,29,'The default subnet mask for a class C network is:','255.0.0.0','255.255.0.0','255.255.255.0','255.255.255.255','C','Class C uses 24 bits for the network portion.','medium',50),
(29,29,'An address ending in all binary ones within a subnet is the:','Network address','Broadcast address','Gateway address','Loopback address','B','All-ones in the host portion addresses every host on the subnet.','hard',55),
-- 30 Routing Basics
(30,30,'A router forwards packets based on the:','MAC address','IP address','Port number','File name','B','Routing decisions use the destination IP address.','easy',40),
(30,30,'A routing table entry with no specific match is called the:','Static route','Default route','Dynamic route','Null route','B','The default route catches everything not matched elsewhere.','medium',50),
(30,30,'Which device connects two different networks?','Hub','Switch','Router','Repeater','C','A router joins separate networks and forwards between them.','easy',40),
(30,30,'The time to live (TTL) field prevents:','Slow transfers','Packets looping forever','Duplicate addresses','Encryption errors','B','TTL decrements at each hop and the packet is dropped at zero.','medium',50),
-- 31 Network Security
(31,31,'A firewall primarily:','Speeds up the network','Filters traffic by rules','Stores backups','Assigns IP addresses','B','It permits or blocks traffic according to a rule set.','easy',40),
(31,31,'Encryption protects data by:','Compressing it','Making it unreadable without a key','Deleting it','Copying it','B','Only a holder of the correct key can recover the plaintext.','easy',40),
(31,31,'An attack that floods a server so it cannot serve users is:','Phishing','Denial of service','SQL injection','Spoofing','B','A DoS attack exhausts the target resources.','medium',45),
(31,31,'HTTPS differs from HTTP because it:','Is faster','Encrypts the connection','Uses less bandwidth','Needs no server','B','HTTPS wraps HTTP in TLS.','easy',40);

INSERT INTO resources (topic_id, title, type, url, description, difficulty, est_minutes, added_by) VALUES
(16,'How a Computer Works','note',NULL,'CPU, memory and input/output explained with a simple diagram.','easy',10,2),
(16,'Inside the CPU','video','https://www.youtube.com/results?search_query=how+cpu+works','Walkthrough of the fetch-decode-execute cycle.','easy',14,2),
(17,'Number System Conversion','note',NULL,'Binary, octal and hexadecimal with worked conversions.','easy',12,2),
(17,'Binary Conversion Practice','practice',NULL,'Twenty conversion exercises with answers.','medium',25,2),
(18,'What an Operating System Does','note',NULL,'Processes, memory management and the file system.','easy',12,2),
(18,'Deadlock Explained','video','https://www.youtube.com/results?search_query=deadlock+operating+system','The four conditions for deadlock, with examples.','medium',15,2),
(19,'Storage Devices Compared','note',NULL,'Hard disks, SSDs and optical media side by side.','easy',10,2),
(19,'File Organisation and Backups','note',NULL,'Directory structures and a sensible backup routine.','easy',10,2),
(20,'Writing Your First Algorithm','note',NULL,'From a problem statement to numbered steps.','easy',10,2),
(20,'Flowchart Symbols','note',NULL,'Every standard symbol with an example of its use.','easy',8,2),
(21,'Variables and Data Types','note',NULL,'Declaring variables and choosing the right type.','easy',10,2),
(21,'Operator Practice Set','practice',NULL,'Arithmetic, comparison and logical operator drills.','easy',20,2),
(22,'Making Decisions in Code','note',NULL,'if, else if and else with runnable examples.','easy',12,2),
(22,'Conditions and Boolean Logic','video','https://www.youtube.com/results?search_query=boolean+logic+programming','AND, OR and NOT explained with truth tables.','medium',14,2),
(23,'Loops Explained','note',NULL,'for, while and do-while compared.','easy',12,2),
(23,'Loop Tracing Exercises','practice',NULL,'Predict the output of fifteen short loops.','medium',25,2),
(24,'Classes and Objects','note',NULL,'Defining a class and creating objects from it.','easy',12,2),
(24,'Encapsulation in Practice','video','https://www.youtube.com/results?search_query=encapsulation+oop','Why data is kept private and exposed through methods.','medium',15,2),
(25,'Inheritance Basics','note',NULL,'Base and derived classes, and what gets inherited.','medium',12,2),
(25,'Types of Inheritance','note',NULL,'Single, multilevel, multiple and hybrid compared.','medium',14,2),
(26,'Overloading vs Overriding','note',NULL,'The difference, with a side-by-side example.','hard',14,2),
(26,'Polymorphism Explained','video','https://www.youtube.com/results?search_query=polymorphism+oop','Compile-time and run-time polymorphism.','hard',18,2),
(27,'Exception Handling Guide','note',NULL,'try, catch, finally and how to use them well.','medium',12,2),
(27,'Common Exception Mistakes','note',NULL,'Why catching everything hides real bugs.','hard',10,2),
(28,'OSI and TCP/IP Models','note',NULL,'Both models layer by layer, and how they map.','medium',14,2),
(28,'Layers in Action','video','https://www.youtube.com/results?search_query=osi+model+explained','A packet followed down and back up the stack.','medium',18,2),
(29,'IP Addressing and Subnets','note',NULL,'Classes, masks and private ranges with examples.','hard',16,2),
(29,'Subnetting Practice','practice',NULL,'Work out network and broadcast addresses.','hard',30,2),
(30,'How Routing Works','note',NULL,'Routing tables, hops and default routes.','medium',12,2),
(30,'Routers, Switches and Hubs','video','https://www.youtube.com/results?search_query=router+vs+switch+vs+hub','What each device does and where it sits.','easy',12,2),
(31,'Network Security Basics','note',NULL,'Firewalls, encryption and common attack types.','medium',14,2),
(31,'HTTPS and TLS','note',NULL,'What the padlock actually guarantees.','medium',10,2);
