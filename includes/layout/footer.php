        <?php if (current_user()): ?>
        </main>
        <footer class="app-footer">
            <span>Inventory &amp; POS System · CSE311.6L Group 06</span>
            <span>Two-database architecture · InnoDB</span>
        </footer>
    </div><!-- /.app-main -->
</div><!-- /.app-shell -->
        <?php else: ?>
</main>
        <?php endif; ?>
<script src="<?= e(asset('assets/js/app.js')) ?>"></script>
</body>
</html>
